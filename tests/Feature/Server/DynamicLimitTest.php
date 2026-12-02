<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\User;
use App\Services\NodeSyncService;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DynamicLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_save_rest_etag_ws_payload_and_subscription_privacy(): void
    {
        $admin = User::create(['email' => 'limit@example.test', 'password' => 'fixture', 'uuid' => Helper::guid(true),
            'token' => Helper::guid(), 'is_admin' => true]);
        Sanctum::actingAs($admin);
        admin_setting(['server_token' => 'fixture-node-token']);
        $base = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        $save = $base . '/server/manage/save';
        $data = ['type' => 'vless', 'name' => 'fixture', 'host' => 'node.example.test', 'port' => 443,
            'server_port' => 443, 'rate' => 1, 'group_ids' => [], 'protocol_settings' => ['tls' => 0, 'network' => 'tcp']];
        $this->postJson($save, $data)->assertOk();
        $node = Server::where('name', 'fixture')->firstOrFail();
        $data['id'] = $node->id;
        $url = '/api/v1/server/UniProxy/config?' . http_build_query(['node_id' => $node->id, 'node_type' => 'vless', 'token' => 'fixture-node-token']);
        $old = $this->getJson($url)->assertOk()->assertJsonPath('dynamic_limit.enabled', false);
        $rule = ['enabled' => true, 'duration' => '20:00-24:00,00:00-02:00', 'trigger_time' => 60,
            'trigger_speed' => 100, 'speed' => 30, 'time' => 600, 'white_user_ids' => [10, 20]];
        $this->postJson($save, $data + ['dynamic_limit' => $rule])->assertOk();
        $result = $this->getJson($url, ['If-None-Match' => $old->headers->get('ETag')])->assertOk();
        $this->assertEquals($rule, $result->json('dynamic_limit'));
        $this->getJson($url, ['If-None-Match' => $result->headers->get('ETag')])->assertStatus(304);
        $this->assertArrayNotHasKey('dynamic_limit', $node->fresh()->toArray());
        $this->postJson($save, $data)->assertOk();
        $this->assertEquals($rule, $node->fresh()->dynamic_limit);
        $this->postJson($save, $data + ['dynamic_limit' => array_merge($rule, ['speed' => 120])])->assertStatus(422);
        $this->assertEquals($rule, $node->fresh()->dynamic_limit);

        Cache::put('node_ws_alive:' . $node->id, true, 60);
        Redis::shouldReceive('publish')->once()->with('node:push', \Mockery::on(function ($message) use ($rule, $node) {
            $event = json_decode($message, true);
            return $event['event'] === 'sync.config' && $event['node_id'] === $node->id && $event['data']['config']['dynamic_limit'] == $rule;
        }));
        NodeSyncService::notifyConfigUpdated($node->id);
        Cache::forget('node_ws_alive:' . $node->id);
        $this->postJson($save, $data + ['dynamic_limit' => ['enabled' => false]])->assertOk();
        $this->getJson($url)->assertJsonPath('dynamic_limit.enabled', false);
    }
}
