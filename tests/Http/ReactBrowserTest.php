<?php

declare(strict_types=1);

use NHA\Http\ReactBrowser;

class ReactBrowserTest extends NHAUnitTestCase
{
    /**
     * @covers \NHA\Http\ReactBrowser
     */
    public function testParseIpconfigDnsExtractsUniqueIpv4BeforeIpv6AndStripsZoneIds(): void
    {
        $sample = <<<'OUT'
            Ethernet adapter Ethernet:

               DNS Servers . . . . . . . . . . . : 2001:578:3f::30%12
                                                   68.105.28.11
                                                   68.105.29.11
                                                   68.105.28.11
               NetBIOS over Tcpip. . . . . . . . : Enabled
            OUT;

        $this->assertSame(
            ['68.105.28.11', '68.105.29.11', '2001:578:3f::30'],
            ReactBrowser::parseIpconfigDns($sample),
        );
    }

    /**
     * @covers \NHA\Http\ReactBrowser
     */
    public function testDnsConfigAcceptsExplicitNumericResolverAndRejectsHostnames(): void
    {
        $config = ReactBrowser::dnsConfig('1.1.1.1');
        $this->assertSame(['1.1.1.1'], $config->nameservers);

        $ipv6 = ReactBrowser::dnsConfig('2606:4700:4700::1111');
        $this->assertSame(['2606:4700:4700::1111'], $ipv6->nameservers);

        $this->expectException(\InvalidArgumentException::class);
        ReactBrowser::dnsConfig('dns.google');
    }

    /**
     * @covers \NHA\Http\ReactBrowser
     */
    public function testForUrlConstructsCleanlyForLiteralIpAndHostname(): void
    {
        $ipBrowser = ReactBrowser::forUrl('http://192.168.0.91:11434/v1');
        $hostBrowser = ReactBrowser::forUrl('https://api.github.com');

        $this->assertInstanceOf(\React\Http\Browser::class, $ipBrowser);
        $this->assertInstanceOf(\React\Http\Browser::class, $hostBrowser);
    }
}
