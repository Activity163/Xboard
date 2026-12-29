<?php

namespace Tests\Unit\Services;

use App\Services\NodeShareLinkParser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class NodeShareLinkParserTest extends TestCase
{
    private const SAMPLE_LINK = 'vless://842697d5-422f-441b-8d4d-d38160b2e0ab@141.101.113.26:8443?security=tls&type=ws&ech=cloudflare-ech.com%2Bhttps%3A%2F%2Fdns.alidns.com%2Fdns-query&host=xql.xql.de5.net&fp=chrome&sni=xql.xql.de5.net&path=%2Fproxyip%3DProxyIP.JP.CMLiussss.net&encryption=none&alpn=#CF%E5%AE%98%E6%96%B9%E4%BC%98%E9%80%8986';

    public function test_parses_user_cf_ws_tls_ech_link(): void
    {
        $parsed = (new NodeShareLinkParser())->parse(self::SAMPLE_LINK);

        $this->assertSame('vless', $parsed['type']);
        $this->assertSame('CF官方优选86', $parsed['name']);
        $this->assertSame('141.101.113.26', $parsed['host']);
        $this->assertSame(8443, $parsed['port']);
        $this->assertSame(8443, $parsed['server_port']);
        $this->assertSame('842697d5-422f-441b-8d4d-d38160b2e0ab', $parsed['external_password']);

        $ps = $parsed['protocol_settings'];
        $this->assertSame('ws', $ps['network']);
        $this->assertSame(1, $ps['tls']);
        $this->assertSame('/proxyip=ProxyIP.JP.CMLiussss.net', $ps['network_settings']['path']);
        $this->assertSame('xql.xql.de5.net', $ps['network_settings']['headers']['Host']);
        $this->assertSame('xql.xql.de5.net', $ps['tls_settings']['server_name']);
        $this->assertTrue($ps['utls']['enabled']);
        $this->assertSame('chrome', $ps['utls']['fingerprint']);
        $this->assertFalse($ps['encryption']['enabled']);
        $this->assertNull($ps['flow']);

        $ech = $ps['tls_settings']['ech'];
        $this->assertTrue($ech['enabled']);
        $this->assertSame('cloudflare-ech.com', $ech['query_server_name']);
        $this->assertSame('https://dns.alidns.com/dns-query', $ech['doh_url']);
    }

    public function test_split_links_supports_newlines_and_flattened_spaces(): void
    {
        $text = self::SAMPLE_LINK . "\n  vless://u2@example.com:443?type=tcp#n2 vless://u3@example.com:443?type=tcp#n3\n\nss://YWVzLTEyOC1nY206cHc=@1.2.3.4:8388#ss";
        $links = NodeShareLinkParser::splitLinks($text);
        $this->assertCount(4, $links);
        $this->assertSame('ss://YWVzLTEyOC1nY206cHc=@1.2.3.4:8388#ss', $links[3]);

        $parser = new NodeShareLinkParser();
        $this->assertSame('u2', $parser->parse($links[1])['external_password']);
        $this->assertSame('u3', $parser->parse($links[2])['external_password']);
    }

    public function test_parses_reality_and_vless_encryption_and_ipv6(): void
    {
        $reality = (new NodeShareLinkParser())->parse(
            'vless://11111111-2222-3333-4444-555555555555@[2001:db8::1]:443?security=reality&type=tcp&flow=xtls-rprx-vision&pbk=PUBKEY123&sid=ab12&sni=www.example.com&fp=firefox#R'
        );
        $this->assertSame('2001:db8::1', $reality['host']);
        $this->assertSame(443, $reality['port']);
        $this->assertSame(2, $reality['protocol_settings']['tls']);
        $this->assertSame('xtls-rprx-vision', $reality['protocol_settings']['flow']);
        $this->assertSame('PUBKEY123', $reality['protocol_settings']['reality_settings']['public_key']);
        $this->assertSame('ab12', $reality['protocol_settings']['reality_settings']['short_id']);
        $this->assertSame('firefox', $reality['protocol_settings']['utls']['fingerprint']);

        $enc = (new NodeShareLinkParser())->parse(
            'vless://uuid@example.com:443?type=xhttp&path=/x&host=cdn.example.com&security=tls&encryption=mlkem768x25519plus.native.0rtt.test#E'
        );
        $this->assertSame('xhttp', $enc['protocol_settings']['network']);
        $this->assertTrue($enc['protocol_settings']['encryption']['enabled']);
        $this->assertSame('mlkem768x25519plus.native.0rtt.test', $enc['protocol_settings']['encryption']['encryption']);
    }

    public function test_parses_inline_base64_ech(): void
    {
        $parsed = (new NodeShareLinkParser())->parse(
            'vless://u@1.1.1.1:443?security=tls&type=ws&ech=AGD%2BDQBcAAAgAAAAtest123%3D#b64ech'
        );
        $ech = $parsed['protocol_settings']['tls_settings']['ech'];
        $this->assertTrue($ech['enabled']);
        $this->assertSame('AGD+DQBcAAAgAAAAtest123=', $ech['config']);
    }

    public function test_parses_vmess_and_ss_links(): void
    {
        $vmessJson = base64_encode(json_encode([
            'v' => '2', 'ps' => 'vm节点', 'add' => 'vm.example.com', 'port' => '443',
            'id' => 'vm-uuid-fixed', 'net' => 'ws', 'type' => 'none', 'host' => 'vm.example.com',
            'path' => '/vmws', 'tls' => 'tls', 'sni' => 'vm.example.com',
        ]));
        $vmess = (new NodeShareLinkParser())->parse('vmess://' . $vmessJson);
        $this->assertSame('vmess', $vmess['type']);
        $this->assertSame('vm-uuid-fixed', $vmess['external_password']);
        $this->assertSame('vm节点', $vmess['name']);
        $this->assertSame(1, $vmess['protocol_settings']['tls']);
        $this->assertSame('/vmws', $vmess['protocol_settings']['network_settings']['path']);

        // SIP002: userinfo 为 base64(method:password)，带 simple-obfs 插件
        $userinfo = rtrim(strtr(base64_encode('chacha20-ietf-poly1305:my-pass'), '+/', '-_'), '=');
        $ss = (new NodeShareLinkParser())->parse(
            'ss://' . $userinfo . '@1.2.3.4:8388/?plugin=obfs-local%3Bobfs%3Dhttp%3Bobfs-host%3Dbing.com#SS%E8%8A%82%E7%82%B9'
        );
        $this->assertSame('shadowsocks', $ss['type']);
        $this->assertSame('my-pass', $ss['external_password']);
        $this->assertSame('chacha20-ietf-poly1305', $ss['protocol_settings']['cipher']);
        $this->assertSame('obfs-local', $ss['protocol_settings']['plugin']);
        $this->assertSame('obfs=http;obfs-host=bing.com', $ss['protocol_settings']['plugin_opts']);
        $this->assertSame('SS节点', $ss['name']);

        // 旧版全串 base64 格式
        $legacy = 'ss://' . base64_encode('aes-256-gcm:pw2@5.6.7.8:8389') . '#Old';
        $legacyParsed = (new NodeShareLinkParser())->parse($legacy);
        $this->assertSame('pw2', $legacyParsed['external_password']);
        $this->assertSame('5.6.7.8', $legacyParsed['host']);
        $this->assertSame(8389, $legacyParsed['port']);
    }

    public function test_rejects_unsupported_or_malformed_links(): void
    {
        $badLinks = [
            'trojan://pass@example.com:443#trojan',
            'vless://uuid-only-no-at',
            'vless://uuid@example.com:99999?type=tcp',
            'vless://uuid@example.com:443?type=hysteria2',
            'not-a-url',
        ];
        foreach ($badLinks as $link) {
            try {
                (new NodeShareLinkParser())->parse($link);
                $this->fail('Should have thrown InvalidArgumentException for: ' . $link);
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
