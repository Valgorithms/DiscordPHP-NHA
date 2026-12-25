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

namespace Tests\Bot;

use NHA\Bot\Env;
use NHAUnitTestCase;

/**
 * @covers \NHA\Bot\Env
 */
final class EnvTest extends NHAUnitTestCase
{
    private string $envFile;

    protected function setUp(): void
    {
        $this->envFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nha-env-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        @unlink($this->envFile);
        putenv('NHA_TEST_ENV_WINS');
        putenv('NHA_TEST_ENV_FROM_FILE');
    }

    public function testRealProcessEnvWinsOverDotEnvEvenWhenSuperglobalEnvIsEmpty(): void
    {
        unset($_ENV['NHA_TEST_ENV_WINS'], $_ENV['NHA_TEST_ENV_FROM_FILE']);
        putenv('NHA_TEST_ENV_WINS=process-value');
        file_put_contents($this->envFile, "NHA_TEST_ENV_WINS=file-value\nNHA_TEST_ENV_FROM_FILE=loaded-value\n");

        Env::load($this->envFile);

        $this->assertSame('process-value', getenv('NHA_TEST_ENV_WINS'));
        $this->assertSame('loaded-value', getenv('NHA_TEST_ENV_FROM_FILE'));
    }
}
