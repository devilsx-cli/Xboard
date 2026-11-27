<?php

namespace Tests\Feature;

use App\Http\Controllers\V1\Client\ClientController;
use App\Protocols\ClashMeta;
use App\Protocols\Shadowrocket;
use App\Protocols\Stash;
use App\Protocols\Surge;
use App\Support\AbstractProtocol;
use Illuminate\Http\Request;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class SubscriptionCompatibilityTest extends TestCase
{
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
