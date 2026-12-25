<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-NHA project.
 *
 * Copyright (c) 2025-present Valithor Obsidion <valithor@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

/*
 * Standalone long-running LLM autoplay runner.
 *
 * Loops observe -> AgentBrain::decide -> submit intent for one agent, forever,
 * until the user stops it (Ctrl+C / SIGTERM). This is the headless twin of the
 * `!nha autoplay on` loop in bot.php — it uses the same NHA\Brain\AutoPlayer, so
 * the behaviour is identical, but it needs no Discord connection.
 *
 *   php autoplay.php                 # the default agent from var/state.json
 *   php autoplay.php <agent_id>      # a specific agent id
 *
 * The agent's action token comes from NHA_TOKEN or, failing that, var/state.json.
 *
 * Env (.env or the environment):
 *   OLLAMA_URL            required — bare origin (native /api/chat) or …/v1 (OpenAI-compatible)
 *   OLLAMA_MODEL          model tag on that server            (default: gemma3:27b)
 *   OLLAMA_NUM_CTX        context window, native mode         (default: 32768)
 *   OLLAMA_TIMEOUT        per-request seconds                 (default: 120)
 *   OLLAMA_THINK          native mode: 0 disables reasoning; unset = model default
 *   NHA_TOKEN             agent action token; falls back to var/state.json
 *   NHA_AUTOPLAY_INTERVAL seconds between turns               (default: 15)
 *   NHA_AUTOPLAY_DRY      1 = decide and print, do NOT submit the intent
 *   NHA_PLANNER           0 = no strategist; the turns run without a plan (default: on)
 *
 * The loop already shrugs off per-turn failures; to also survive a hard crash of
 * the PHP process, run it under a supervisor:
 *   POSIX:   while true; do php autoplay.php; echo "restarting in 3s"; sleep 3; done
 *   Windows: run-autoplay.bat   (or: `:loop` / `php autoplay.php` / `timeout /t 3` / `goto loop`)
 */

namespace NHA;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use NHA\Bot\Env;
use NHA\Brain\AgentBrain;
use NHA\Brain\AutoPlayer;
use NHA\Brain\OllamaClient;
use NHA\Brain\Planner;
use NHA\Mesh\MeshConfig;
use NHA\Mesh\MeshRuntime;
use NHA\Mesh\RigmeshBridge;
use Psr\Log\NullLogger;
use React\EventLoop\Loop;

use function React\Promise\set_rejection_handler;

/**
 * Project base dir — resilient to being run as a phpacker/phpmicro binary from
 * `bin/build/<name>/<platform>/` (directly or via a shortcut, any cwd): walk up
 * from the real executable path, then the working directory, to the first
 * ancestor with `vendor/autoload.php` or a `.env`.
 */
$baseDir = (static function (): string {
    $seen = [];
    foreach ([\Phar::running(false) ?: null, __FILE__, \getcwd() ?: null] as $start) {
        if ($start === null) {
            continue;
        }
        $dir = \is_dir($start) ? $start : \dirname((string) \preg_replace('#^phar://#', '', $start));
        for ($i = 0; $i < 12; $i++) {
            if (isset($seen[$dir])) {
                break;
            }
            $seen[$dir] = true;
            if (\is_file($dir . '/vendor/autoload.php') || \is_file($dir . '/.env')) {
                return $dir;
            }
            if (($up = \dirname($dir)) === $dir) {
                break;
            }
            $dir = $up;
        }
    }

    return \getcwd() ?: __DIR__;
})();

$autoload = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ . '/vendor/autoload.php'
    : (is_file($baseDir . '/vendor/autoload.php') ? $baseDir . '/vendor/autoload.php' : null);
$autoload
    ? require $autoload
    : exit("Composer autoloader not found. Run `composer install`, or keep the binary inside the project directory.\n");

// --- .env (only fills vars not already in the environment) -------------------
$envPath = Env::locate($baseDir);
if ($envPath !== null) {
    Env::load($envPath);
}

$url = getenv('OLLAMA_URL')
    ?: exit("Set OLLAMA_URL (e.g. http://192.168.0.91:11434/v1 or a bare origin for the native API).\n");
$model = getenv('OLLAMA_MODEL') ?: 'gemma3:27b';
$numCtx = (int) (getenv('OLLAMA_NUM_CTX') ?: 32768);
$reqTimeout = (float) (getenv('OLLAMA_TIMEOUT') ?: 120);
$think = match (getenv('OLLAMA_THINK')) {
    '1', 'true' => true,
    '0', 'false' => false,
    default => null,
};
$interval = max(1.0, (float) (getenv('NHA_AUTOPLAY_INTERVAL') ?: 15));
$dryRun = in_array(getenv('NHA_AUTOPLAY_DRY'), ['1', 'true'], true);

$loop = Loop::get();

$logger = new Logger('autoplay', [
    new StreamHandler('php://stdout', Level::Debug)
        ->setFormatter(new LineFormatter(null, 'H:i:s', true, true, true)),
]);

$statePath = $baseDir . '/var/state.json';
$state = new StateStore($statePath);
$agentId = isset($argv[1]) ? (int) $argv[1] : (int) ($state->getDefaultAgent() ?? 0);
if ($agentId <= 0) {
    exit("No agent id. Pass one (php autoplay.php <id>) or set a default agent in var/state.json.\n");
}
// var/state.json is the bot's source of truth (written by /nha register|login);
// prefer it when non-empty, and treat NHA_TOKEN as fallback when it has none.
$storedToken = $state->getDefaultAgentToken();
$envToken = getenv('NHA_TOKEN') ?: '';
$token = ($storedToken !== null && $storedToken !== '') ? $storedToken : $envToken;
$tokenSource = ($storedToken !== null && $storedToken !== '') ? 'state.json' : ($envToken !== '' ? 'NHA_TOKEN' : 'none');
$secrets = array_values(array_filter([$token, $envToken, (string) (getenv('TOKEN') ?: '')], static fn(string $s): bool => $s !== ''));
$scrub = static fn(string $msg): string => RigmeshBridge::scrubSecrets($msg, $secrets);

if ($token === '' && ! $dryRun) {
    $logger->warning('No agent token (var/state.json / NHA_TOKEN) — intent submission will fail. Use NHA_AUTOPLAY_DRY=1 to test.');
}

// Fail-soft Rigmesh integration for headless autoplay: signed audit trail,
// loopback IPC availability, and chunked state backup support. RAM cache stays
// disabled by default here since autoplay does not use DiscordPHP caching.
$meshConfig = MeshConfig::fromEnv($_ENV + getenv(), MeshConfig::DEFAULT_AUTOPLAY_PEER_ID, defaultRamCache: false);
$meshRuntime = MeshRuntime::create(
    config: $meshConfig,
    baseDir: $baseDir,
    ownerId: Env::string('OWNER_ID'),
    statePath: $statePath,
    logger: $logger,
    loop: $loop,
);
$auditTrail = $meshRuntime->auditTrail();

// NHA extends the Discord client and its constructor unconditionally opens a
// Discord gateway connection, which 4004s with the empty token used here. That
// is harmless for autoplay (which only needs the NHA REST client), but noisy:
// give the Discord half a silent logger and swallow its auth-failure rejection.
set_rejection_handler(static function (\Throwable $e) use ($logger, $scrub): void {
    if ($e instanceof \Discord\Http\Exceptions\InvalidTokenException) {
        return;
    }
    $logger->warning('unhandled rejection: ' . $scrub($e->getMessage()));
});

$nha = new NHA([
    'nha_token' => $token,
    'nha_base_url' => getenv('NHA_BASE_URL') ?: '',
    'token' => '',
    'logger' => new NullLogger(),
    'loop' => $loop,
    'disableVoiceClient' => true,
]);
$ollama = new OllamaClient($url, $model, null, $reqTimeout, $numCtx, $loop, $think);
$brain = new AgentBrain($ollama);
// The strategist shares the model; NHA_PLANNER=0 runs the turns without a plan.
$player = new AutoPlayer($nha, $brain, $state, getenv('NHA_PLANNER') === '0' ? null : new Planner($ollama));

$logger->info(sprintf(
    'autoplay agent #%d  model=%s  every=%.0fs  think=%s  token=%s%s  rigmesh_ipc=%s  ->  %s',
    $agentId,
    $model,
    $interval,
    var_export($think, true),
    $tokenSource . ($token !== '' ? ' …' . substr($token, -4) : ''),
    $dryRun ? '  [DRY RUN]' : '',
    $meshRuntime->bridge()->probeAvailable() ? 'available' : 'offline',
    $url,
));

$auditTrail->record('autoplay', 'autoplay.start', 'observe', 'ok', [
    'agent_id' => $agentId,
    'model' => $model,
    'interval_s' => (int) $interval,
    'dry_run' => $dryRun,
    'ipc_available' => $meshRuntime->bridge()->probeAvailable(),
    'ram_cache' => $meshRuntime->cacheFactory() !== null,
], actorPrefix: 'nha');

$busy = false;
$stopping = false;
$leaseHolder = 'autoplay.php:' . getmypid();
$lastAuditError = ['msg' => '', 'at' => 0];
$auditError = static function (string $op, string $safeMsg) use (&$lastAuditError, $auditTrail, $agentId): void {
    $now = time();
    if ($safeMsg === $lastAuditError['msg'] && $now - $lastAuditError['at'] < 300) {
        return;
    }
    $lastAuditError = ['msg' => $safeMsg, 'at' => $now];
    $auditTrail->record('autoplay', $op, 'observe', 'error', [
        'agent_id' => $agentId,
        'error' => mb_substr($safeMsg, 0, 200),
    ], actorPrefix: 'nha');
};

$turn = function () use (&$busy, &$stopping, $player, $brain, $nha, $agentId, $token, $dryRun, $logger, $loop, $interval, $leaseHolder, $scrub, $auditError): void {
    if ($busy || $stopping) {
        return;
    }
    $busy = true;

    $done = function () use (&$busy, &$stopping, $loop): void {
        $busy = false;
        if ($stopping) {
            $loop->stop();
        }
    };

    try {
        $promise = $dryRun
            ? $nha->observe($agentId)->then(fn($obs) => $brain->decide($obs))->then(
                static fn(?array $d) => $d === null
                    ? "💤 #{$agentId}: brain chose to wait"
                    : "🧪 #{$agentId} would → {$d['verb']} " . json_encode($d['args'], JSON_UNESCAPED_SLASHES)
                        . ($d['reason'] !== '' ? "\n> {$d['reason']}" : ''),
            )
            : $player->step($agentId, $token, $leaseHolder, (int) $interval);

        $promise->then(
            // The turn's record rides along as the log line's JSON context —
            // `{"tick":…,"source":"override","proposed":{…},"latency_ms":…}` —
            // so who decided each turn can be counted instead of guessed.
            static fn(string $line) => $logger->info($scrub($line), $player->lastTurn($agentId)),
            static function (\Throwable $e) use ($logger, $scrub, $auditError): void {
                $safe = $scrub($e->getMessage());
                $logger->warning("turn failed: {$safe}");
                $auditError('autoplay.turn_failed', $safe);
            },
        )->finally($done);
    } catch (\Throwable $e) {
        $safe = $scrub($e->getMessage());
        $logger->warning("turn threw: {$safe}");
        $auditError('autoplay.turn_threw', $safe);
        $done();
    }
};

// Graceful stop where the platform supports POSIX signals (Linux/macOS with
// ext-pcntl / ext-uv). On Windows, Ctrl+C hard-terminates the process, which is
// still a clean "user stopped it".
$installSignal = static function (int $signal) use ($loop, &$stopping, &$busy, $logger, $state, $leaseHolder): void {
    try {
        $loop->addSignal($signal, function () use ($loop, &$stopping, &$busy, $logger, $state, $leaseHolder): void {
            if ($stopping) {
                $loop->stop();

                return;
            }
            $stopping = true;
            // Hand the lease back now so bot.php's loop can pick up on its very
            // next tick instead of waiting out the TTL. Any in-flight turn has
            // already passed its acquire check and won't touch the lease again.
            $state->releaseAutoplayLease($leaseHolder);
            $logger->info($busy ? 'stop requested — finishing the current turn…' : 'stop requested');
            if (! $busy) {
                $loop->stop();
            }
        });
    } catch (\Throwable) {
        // Signals unsupported on this platform; Ctrl+C will just kill the process.
    }
};
$installSignal(defined('SIGINT') ? SIGINT : 2);
$installSignal(defined('SIGTERM') ? SIGTERM : 15);

// Windows has no POSIX signals to deliver, so the handler above never runs
// there and every Ctrl+C orphaned the lease for its full TTL — the next runner
// then sat out ~45s logging "another driver holds the lease" at a process that
// no longer existed. `sapi_windows_set_ctrl_handler()` is the platform's own
// equivalent and fires for Ctrl+C and Ctrl+Break.
//
// It cannot cover everything: a `Stop-Process -Force` (or a crash) terminates
// without notice, and no handler in any language sees that. The OS-held driver
// lock in AutoplayLeaseTrait is what covers those — the kernel drops it when
// the process dies, however it dies. This handler is the polite path; that lock
// is the guarantee.
if (function_exists('sapi_windows_set_ctrl_handler')) {
    @sapi_windows_set_ctrl_handler(static function (int $event) use ($loop, &$stopping, &$busy, $logger, $state, $leaseHolder): void {
        if ($stopping) {
            $loop->stop();

            return;
        }
        $stopping = true;
        $state->releaseAutoplayLease($leaseHolder);
        $logger->info($busy ? 'stop requested — finishing the current turn…' : 'stop requested');
        if (! $busy) {
            $loop->stop();
        }
    });
}

$cleanedUp = false;
$shutdown = static function () use (&$cleanedUp, $state, $leaseHolder, $auditTrail, $meshRuntime, $agentId): void {
    if ($cleanedUp) {
        return;
    }
    $cleanedUp = true;
    $state->releaseAutoplayLease($leaseHolder);
    $auditTrail->record('autoplay', 'autoplay.shutdown', 'observe', 'ok', ['agent_id' => $agentId], actorPrefix: 'nha');
    $meshRuntime->shutdown();
};

// Last line of defence for any exit that still runs PHP's shutdown sequence —
// an uncaught throwable, a fatal, an `exit()` from anywhere. Cheap, idempotent
// (the release is a no-op unless this process still holds the lease), and it
// costs nothing on the normal path.
register_shutdown_function($shutdown);

$loop->futureTick($turn);                 // first turn now, not after one interval
$loop->addPeriodicTimer($interval, $turn);

$loop->run();

$shutdown();
$logger->info('autoplay stopped.');
