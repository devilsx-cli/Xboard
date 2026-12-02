<?php

namespace Tests\Feature;

use App\Http\Middleware\RequestLog;
use App\Models\AdminAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\TestCase;

class AdminAuditPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_records_template_and_ids_only(): void
    {
        $request = Request::create('/api/v2/private-entry/user/update/value?secret=fixture', 'POST', [
            'id' => '24', 'config' => ['nested' => ['credential' => 'fixture']], 'node_id' => ['value']
        ]);
        $request->setUserResolver(fn () => (object) ['id' => 1, 'is_admin' => true]);
        $request->setRouteResolver(fn () => new Route('POST', 'api/v2/private-entry/user/update/{value}', fn () => null));
        (new RequestLog())->handle($request, fn () => response('ok'));
        $row = AdminAuditLog::sole();
        $this->assertSame('api/v2/{admin}/user/update/{value}', $row->uri);
        $this->assertSame(['id' => 24], json_decode($row->request_data, true));
        $this->assertStringNotContainsString('private-entry', $row->action);
    }
}
