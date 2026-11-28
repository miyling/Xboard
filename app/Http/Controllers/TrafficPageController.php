<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TrafficPageController extends Controller
{
    public function user(Request $request): Response
    {
        if (admin_setting('app_url') && admin_setting('safe_mode_enable', 0)) {
            abort_unless($request->getHost() === parse_url(admin_setting('app_url'), PHP_URL_HOST), 403);
        }
        return $this->page(false, '/api/v1/user/stat/traffic-usage');
    }

    public function admin(): Response
    {
        $prefix = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        return $this->page(true, '/api/v2/' . trim($prefix, '/') . '/traffic-audit');
    }

    private function page(bool $admin, string $apiBase): Response
    {
        // 页面壳不含任何统计数据；数据接口独立做用户或管理员鉴权。
        return response()->view('traffic.index', ['admin' => $admin, 'apiBase' => $apiBase])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'same-origin')
            ->header('X-Frame-Options', 'DENY');
    }
}
