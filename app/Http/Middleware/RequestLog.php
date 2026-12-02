<?php

namespace App\Http\Middleware;

use App\Models\AdminAuditLog;
use Closure;

class RequestLog
{
    private const AUDIT_IDS = ['id', 'user_id', 'plan_id', 'node_id', 'order_id', 'ticket_id'];

    public function handle($request, Closure $next)
    {
        if ($request->method() !== 'POST') {
            return $next($request);
        }

        $response = $next($request);

        try {
            $admin = $request->user();
            if (!$admin || !$admin->is_admin) {
                return $response;
            }

            $route = $request->route()?->uri() ?? '';
            $uri = preg_replace('#^(api/v[12])/[^/]+/#', '$1/{admin}/', $route);
            $action = $uri === '' ? 'admin.request' : $this->resolveAction($uri);
            // Request bodies may contain arbitrary plugin credentials and message text.
            $data = [];
            foreach (self::AUDIT_IDS as $field) {
                $id = $request->input($field);
                if ((is_int($id) || is_string($id)) && ctype_digit((string) $id) && strlen((string) $id) <= 19) {
                    $data[$field] = (int) $id;
                }
            }

            AdminAuditLog::insert([
                'admin_id' => $admin->id,
                'action' => $action,
                'method' => $request->method(),
                'uri' => $uri ?: 'admin',
                'request_data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'ip' => $request->getClientIp(),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Audit log write failed', ['exception_type' => get_class($e)]);
        }

        return $response;
    }

    private function resolveAction(string $path): string
    {
        // api/v2/{secure_path}/user/update → user.update
        $path = preg_replace('#^api/v[12]/[^/]+/#', '', $path);
        // gift-card/create-template → gift_card.create_template
        $path = str_replace('-', '_', $path);
        // user/update → user.update, server/manage/sort → server_manage.sort
        $segments = explode('/', $path);
        $method = array_pop($segments);
        $resource = implode('_', $segments);

        return $resource . '.' . $method;
    }
}

