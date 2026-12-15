<?php

namespace Tests\Feature;

use App\Http\Controllers\V1\Client\ClientController;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Protocols\Shadowrocket;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Protocols\Surge;
use App\Support\AbstractProtocol;
use App\Support\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class SubscriptionCompatibilityTest extends TestCase
{
    public function test_mihomo_alias_and_platform_named_surge_user_agents(): void
    {
        $read = new ReflectionMethod(ClientController::class, 'getClientInfo');
        foreach (['mihomo/1.19.30' => ['mihomo', '1.19.30'], 'Surge iOS/6.0' => ['surge', '6.0']] as $agent => [$name, $version]) {
            $request = Request::create('/s/example', server: ['HTTP_USER_AGENT' => $agent]);
            $info = $read->invoke(new ClientController(), $request);
            $this->assertSame($name, $info['name']);
            $this->assertSame($version, $info['version']);
        }
    }

    public function test_client_version_comes_from_the_matching_user_agent_product(): void
    {
        $controller = new ClientController();
        $method = new ReflectionMethod($controller, 'getClientInfo');
        $request = Request::create('/s/example?flag=surge', server: [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 Surge/6.12.0',
        ]);

        $this->assertSame([
            'flag' => 'surge', 'name' => 'surge', 'version' => '6.12.0',
        ], $method->invoke($controller, $request));
    }

    public function test_clash_verge_products_keep_the_verge_name_and_version(): void
    {
        $read = new ReflectionMethod(ClientController::class, 'getClientInfo');
        foreach ([
            ['clash-verge/v2.5.2', '', 'verge', '2.5.2'],
            ['Clash Verge Rev/2.5.2', '', 'verge', '2.5.2'],
            ['clash-verge-rev/v2.5.2', '?flag=clash-verge-rev', 'verge', '2.5.2'],
            ['clash-verge/v2.5.2 mihomo/1.19.34', '', 'mihomo', '1.19.34'],
            ['clash-verge/v2.5.2', '?flag=clash', 'clash', null],
        ] as [$agent, $query, $name, $version]) {
            $request = Request::create('/s/example' . $query, server: ['HTTP_USER_AGENT' => $agent]);
            $info = $read->invoke(new ClientController(), $request);
            $this->assertSame($name, $info['name']);
            $this->assertSame($version, $info['version']);
        }
    }

    public function test_legacy_clashmeta_flag_selects_the_mihomo_generator(): void
    {
        $read = new ReflectionMethod(ClientController::class, 'getClientInfo');
        $request = Request::create('/s/example?flag=clashmeta', server: [
            'HTTP_USER_AGENT' => 'mihomo/1.19.34',
        ]);
        $client = $read->invoke(new ClientController(), $request);

        $this->assertSame('clashmeta', $client['name']);
        $this->assertSame(ClashMeta::class, app('protocols.manager')->matchProtocolClassName($client['name']));
    }

    public function test_all_invalid_protocol_filters_do_not_select_every_server(): void
    {
        $controller = new ClientController();
        $types = new ReflectionMethod($controller, 'parseRequestedTypes');
        $filter = new ReflectionMethod($controller, 'filterServers');
        $servers = [['type' => 'vless', 'name' => 'VLESS']];

        $this->assertSame([], $filter->invoke($controller, $servers, $types->invoke($controller, 'vlsss'), null));
        $this->assertSame($servers, $filter->invoke($controller, $servers, $types->invoke($controller, null), null));
    }

    public function test_stash_applies_the_existing_anytls_minimum_version(): void
    {
        $servers = [['type' => 'anytls', 'name' => 'AnyTLS']];
        $visibleServers = new ReflectionProperty(AbstractProtocol::class, 'servers');

        $this->assertSame([], $visibleServers->getValue(new Stash([], $servers, 'stash', '3.2.9')));
        $this->assertSame($servers, $visibleServers->getValue(new Stash([], $servers, 'stash', '3.3.0')));
    }

    public function test_surge_accepts_supported_hysteria2_release_versions_and_builds(): void
    {
        $servers = [['type' => 'hysteria', 'protocol_settings' => ['version' => 2]]];
        $visibleServers = new ReflectionProperty(AbstractProtocol::class, 'servers');

        $this->assertSame($servers, $visibleServers->getValue(new Surge([], $servers, 'surge', '6.12.0')));
        $this->assertSame($servers, $visibleServers->getValue(new Surge([], $servers, 'surge', '5.4.0', 'Surge/5.4.0 macOS')));
        $this->assertSame([], $visibleServers->getValue(new Surge([], $servers, 'surge', '5.4.0', 'Surge/5.4.0 iOS')));
        $this->assertSame([], $visibleServers->getValue(new Surge([], $servers, 'surge', '2397')));
        $this->assertSame($servers, $visibleServers->getValue(new Surge([], $servers, 'surge', '2398')));
    }

    public function test_stash_preserves_vless_tls_vision_flow_and_sni(): void
    {
        $stash = new Stash([], [], 'stash', '3.6.0');
        $node = ['name' => '节点 ⭐ 原名', 'host' => 'edge.example.com', 'port' => 443];
        $settings = ['network' => 'tcp', 'tls' => 1, 'flow' => 'xtls-rprx-vision',
            'tls_settings' => ['server_name' => 'sni.example.com']];
        $tls = $stash->buildVless('sample', $node + ['protocol_settings' => $settings]);
        $this->assertSame($node['name'], $tls['name']);
        $this->assertTrue($tls['tls']);
        $this->assertSame('xtls-rprx-vision', $tls['flow']);
        $this->assertSame('sni.example.com', $tls['sni']);

        $settings['flow'] = 'none';
        $this->assertArrayNotHasKey('flow', $stash->buildVless('sample', $node + ['protocol_settings' => $settings]));
        $settings['tls'] = 2;
        $settings['flow'] = 'xtls-rprx-vision';
        $settings['reality_settings'] = ['server_name' => 'reality.example.com', 'public_key' => 'sample-key', 'short_id' => 'abcd'];
        $reality = $stash->buildVless('sample', $node + ['protocol_settings' => $settings]);
        $this->assertSame('xtls-rprx-vision', $reality['flow']);
        $this->assertSame('abcd', $reality['reality-opts']['short-id']);
    }

    private function surgeRealitySettings(): array
    {
        return [
            'tls' => 2, 'network' => 'tcp', 'flow' => 'xtls-rprx-vision',
            'reality_settings' => [
                'server_name' => 'sni.example.com', 'short_id' => 'aabbccdd',
                'public_key' => rtrim(strtr(base64_encode(str_repeat('x', 32)), '+/', '-_'), '='),
            ],
        ];
    }

    public function test_surge_subscription_includes_vless_regardless_of_reported_version(): void
    {
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        $this->app->forgetInstance(Setting::class);
        $cache = Cache::store('redis');
        $cache->put(Setting::CACHE_KEY, ['show_info_to_server_enable' => 0, 'show_protocol_to_server_enable' => 0]);
        $cache->put('subscribe_template:surge', "[Proxy]\n\$proxies\n[Proxy Group]\nTest = select, \$proxy_group");

        $user = ['token' => 'example', 'u' => 0, 'd' => 0, 'transfer_enable' => 1073741824, 'expired_at' => null];
        $server = [
            'type' => 'vless', 'name' => '香港 ⭐ 原名', 'host' => 'edge.example.com', 'port' => 443, 'password' => 'test-user',
            'protocol_settings' => $this->surgeRealitySettings(),
        ];
        $invalid = $server;
        $invalid['name'] = 'Invalid Reality';
        $invalid['protocol_settings']['network'] = 'ws';

        $controller = new ClientController();
        foreach ([
            ['Surge iOS/4037 SurgeCore/6012000', ''],
            ['Surge', ''],
            ['Surge/5.22 iOS', ''],
            ['Surge/6.0.1', ''],
            ['Surge/6.11 macOS', ''],
            ['Surge/12859 macOS', ''],
            ['Surge/6.12 macOS', ''],
            ['Mozilla/5.0', '?flag=surge'],
        ] as [$agent, $query]) {
            $request = Request::create('/s/example' . $query, server: ['HTTP_USER_AGENT' => $agent]);
            $body = $controller->doSubscribe($request, $user, [$server, $invalid])->getContent();
            $this->assertStringContainsString('香港 ⭐ 原名 = vless,edge.example.com,443,username=test-user', $body, $agent);
            $this->assertStringContainsString('Test = select, 香港 ⭐ 原名', $body, $agent);
            $this->assertStringNotContainsString('Invalid Reality', $body, $agent);
        }
    }

    public function test_surge_vless_uses_documented_transport_fields(): void
    {
        $server = ['name' => '香港 ⭐ 原名', 'host' => 'edge.example.com', 'port' => 443, 'type' => 'vless'];
        $reality = $this->surgeRealitySettings();
        $key = $reality['reality_settings']['public_key'];

        $line = Surge::buildVless('test-user', $server + ['protocol_settings' => $reality]);
        $this->assertStringStartsWith('香港 ⭐ 原名 = vless,edge.example.com,443,username=test-user', $line);
        $this->assertStringContainsString('flow=xtls-rprx-vision', $line);
        $this->assertStringContainsString("sni=sni.example.com,reality-public-key={$key},reality-short-id=aabbccdd", $line);

        foreach ([
            'ws' => 'ws=true,ws-path=/proxy,ws-headers=Host:front.example.com',
            'httpupgrade' => 'ws=true,ws-http-upgrade=true,ws-path=/proxy,ws-headers=Host:front.example.com',
            'grpc' => 'grpc=true,grpc-service-name=proxy',
            'xhttp' => 'xhttp=true,xhttp-path=/proxy,xhttp-mode=packet-up',
        ] as $network => $options) {
            $profile = ['network' => $network, 'tls' => 1, 'network_settings' => [
                'path' => '/proxy', 'headers' => ['Host' => 'front.example.com'], 'serviceName' => 'proxy', 'mode' => 'packet-up',
            ]];
            $this->assertStringContainsString($options, Surge::buildVless('test-user', $server + ['protocol_settings' => $profile]));
        }

        $reality['network'] = 'ws';
        $this->assertSame('', Surge::buildVless('test-user', $server + ['protocol_settings' => $reality]));
    }

    public function test_ss2022_links_encode_the_two_keys_without_changing_the_node_name(): void
    {
        $server = ['name' => '节点 ⭐ 原名', 'host' => '2001:db8::1', 'port' => 8443];
        foreach (['2022-blake3-aes-128-gcm' => 16, '2022-blake3-aes-256-gcm' => 32] as $cipher => $size) {
            $password = base64_encode(str_repeat("\xff", $size)) . ':' . base64_encode(str_repeat("\xfa", $size));
            $entry = $server + ['password' => $password, 'protocol_settings' => ['cipher' => $cipher]];
            foreach ([General::class, Shadowrocket::class] as $class) {
                $link = trim($class::buildShadowsocks('ignored', $entry));
                $this->assertStringStartsWith("ss://{$cipher}:" . rawurlencode($password) . '@[2001:db8::1]:8443', $link);
                $this->assertSame($server['name'], rawurldecode(parse_url($link, PHP_URL_FRAGMENT)));
            }
            $this->assertStringContainsString("password={$password}", Surge::buildShadowsocks($password, $entry));
            $this->assertSame($password, ClashMeta::buildShadowsocks($password, $entry)['password']);
        }
    }

    public function test_anytls_alpn_and_plain_vless_flow_use_client_native_types(): void
    {
        $server = ['name' => 'Original ⭐', 'host' => 'edge.example.com', 'port' => 443];
        $settings = ['alpn' => 'h2, http/1.1', 'tls' => ['server_name' => 'sni.example.com']];
        $singBox = new SingBox([], [], 'sing-box', '1.13.0');
        $anytls = new ReflectionMethod(SingBox::class, 'buildAnyTLS');
        $vless = new ReflectionMethod(SingBox::class, 'buildVless');
        $profile = $anytls->invoke($singBox, 'sample', $server + ['protocol_settings' => $settings]);
        $this->assertSame(['h2', 'http/1.1'], $profile['tls']['alpn']);
        $this->assertSame('sni.example.com', $profile['tls']['server_name']);
        $this->assertArrayNotHasKey('alpn', $anytls->invoke($singBox, 'sample', $server)['tls']);
        $this->assertSame(['h2', 'http/1.1'], ClashMeta::buildAnyTLS('sample', $server + ['protocol_settings' => $settings])['alpn']);
        $plain = $server + ['protocol_settings' => ['network' => 'tcp', 'flow' => 'none', 'tls' => 0]];
        $this->assertArrayNotHasKey('flow', $vless->invoke($singBox, 'sample', $plain));
        $this->assertArrayNotHasKey('flow', ClashMeta::buildVless('sample', $plain));

        $reality = $server + ['protocol_settings' => ['network' => 'tcp', 'tls' => 2]];
        $this->assertSame(['enabled' => true, 'fingerprint' => 'chrome'], $vless->invoke($singBox, 'sample', $reality)['tls']['utls']);
    }

    public function test_existing_protocol_generators_keep_required_transport_fields(): void
    {
        $server = ['host' => 'example.com', 'port' => 443, 'name' => 'Test'];

        $trojan = Surge::buildTrojan('sample', $server + ['protocol_settings' => [
            'network' => 'ws',
            'network_settings' => ['path' => '/trojan', 'headers' => ['Host' => 'ws.example.com']],
        ]]);
        $this->assertStringContainsString('ws=true,ws-path=/trojan,ws-headers=Host:ws.example.com', $trojan);

        $hysteria = Surge::buildHysteria('sample', $server + ['protocol_settings' => [
            'version' => 2,
            'tls' => ['server_name' => 'example.com'],
            'obfs' => ['open' => true, 'type' => 'salamander', 'password' => 'sample-obfs'],
        ]]);
        $this->assertStringContainsString('salamander-password=sample-obfs', $hysteria);

        $mieru = ClashMeta::buildMieru('sample', $server + ['ports' => '4000-4010']);
        $this->assertArrayNotHasKey('port', $mieru);
        $this->assertSame('4000-4010', $mieru['port-range']);

        $vless = Shadowrocket::buildVless('sample', $server + ['protocol_settings' => [
            'flow' => 'none',
            'tls' => 0,
        ]]);
        $this->assertStringNotContainsString('tls=1', $vless);
    }
}
