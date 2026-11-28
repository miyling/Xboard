<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TrafficPageController extends Controller
{
    public function user(Request $request): Response
    {
        if (admin_setting('app_url') && admin_setting('safe_mode_enable', 0)) {
            abort_unless($request->getHost() === parse_url(admin_setting('app_url'), PHP_URL_HOST), 403);
        }

        return response()->view('traffic.index')
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'same-origin')
            ->header('X-Frame-Options', 'DENY');
    }

    public function admin(): RedirectResponse
    {
        return new RedirectResponse(self::adminLocation());
    }

    public static function adminLocation(): string
    {
        // 固定版本的后台将 /server 用作无默认子页的管理分组。
        return route('admin.index', [], false) . '#/server?view=traffic-audit';
    }
}
