<?php

namespace Tests\Feature\Server;

use App\Http\Requests\Admin\ServerSave;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ServerSaveValidationTest extends TestCase
{
    public function test_custom_outbound_validation_preserves_native_settings(): void
    {
        $settings = ['server' => 'exit.example.test', 'server_port' => 1080, 'version' => '5'];
        $data = [
            'type' => 'shadowsocks', 'name' => 'node', 'host' => 'node.example.test',
            'port' => 443, 'server_port' => 443, 'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm'],
            'custom_outbounds' => [['tag' => 'exit', 'protocol' => 'socks', 'settings' => $settings]],
        ];
        $request = ServerSave::create('/', 'POST', $data);
        $this->assertSame($settings, Validator::make($data, $request->rules())->validated()['custom_outbounds'][0]['settings']);

        $data['custom_outbounds'][0]['protocol'] = 'direct';
        $data['custom_outbounds'][0]['settings']['server_port'] = 0;
        $errors = Validator::make($data, $request->rules())->errors();
        $this->assertTrue($errors->has('custom_outbounds.0.protocol'));
        $this->assertTrue($errors->has('custom_outbounds.0.settings'));
    }
}
