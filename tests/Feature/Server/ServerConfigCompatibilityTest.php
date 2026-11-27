<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerRoute;
use App\Models\User;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServerConfigCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_shadowsocks_2022_uses_the_same_key_for_subscriptions_and_child_nodes(): void
    {
        foreach (['2022-blake3-aes-128-gcm' => 16, '2022-blake3-aes-256-gcm' => 32, '2022-blake3-chacha20-poly1305' => 32] as $cipher => $size) {
            $attributes = ['type' => 'shadowsocks', 'protocol_settings' => ['cipher' => $cipher]];
            $parent = new Server($attributes + ['created_at' => 1730000000]);
            $child = new Server($attributes + ['created_at' => 1730000001, 'parent_id' => 1]);
            $child->setRelation('parent', $parent);
            $user = new User(['uuid' => 'e49cb982-ead1-4f73-8c3e-86c231e1977e']);

            $key = ServerService::buildNodeConfig($parent)['server_key'];
            $this->assertSame($size, strlen(base64_decode($key, true)));
            $this->assertSame($key, ServerService::buildNodeConfig($child)['server_key']);
            $this->assertSame($key, explode(':', $child->generateServerPassword($user))[0]);
        }
    }

    public function test_anytls_sends_alpn_and_explicit_certificate_mode_in_route_order(): void
    {
        $first = ServerRoute::create(['remarks' => 'first', 'match' => ['example.test'], 'action' => 'block']);
        $second = ServerRoute::create(['remarks' => 'second', 'match' => ['example.test'], 'action' => 'direct']);
        $node = new Server([
            'type' => 'anytls',
            'protocol_settings' => ['alpn' => 'h2, http/1.1', 'padding_scheme' => ['stop=8', '0=30-30']],
            'cert_config' => ['mode' => 'none'],
            'route_ids' => [$second->id, $first->id],
        ]);

        $config = ServerService::buildNodeConfig($node);
        $this->assertSame(['h2', 'http/1.1'], $config['tls_settings']['alpn']);
        $this->assertSame(['stop=8', '0=30-30'], $config['padding_scheme']);
        $this->assertSame('none', $config['cert_config']['cert_mode']);
        $this->assertSame([$second->id, $first->id], $config['routes']->pluck('id')->all());
    }
}
