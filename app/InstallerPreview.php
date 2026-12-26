<?php
declare(strict_types=1);

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Only authenticate against the installed site. No real settings, secrets or installer instance. */
final class InstallerPreview
{
    public function show(Request $request)
    {
        abort_unless(config('app.preview') === true && config('app.env') === 'staging', 404);
        // Portal::account() also updates devices.last_seen; keep this route read-only.
        $session = $request->session();
        if (!$session->has('uid')) return redirect('/login');
        $user = DB::table('users')->select('id','role','auth_epoch')
            ->where(['id'=>(int)$session->get('uid'), 'enabled'=>1])->whereNull('legacy');
        $user = $user->first();
        abort_unless($user && $user->auth_epoch === $session->get('epoch')
            && $session->has('device_id')
            && DB::table('devices')->where(['user_id'=>$user->id, 'id'=>$session->get('device_id'), 'revoked'=>0])->exists()
            && Accounts::owner($user), 403);
        if ($request->isMethod('post')) {
            $token = $request->post('_token');
            abort_unless(is_string($token) && hash_equals($session->token(), $token), 419);
            abort_if(array_diff(array_keys($request->all()), ['_token','action','scenario']), 422);
            $action = $request->post('action');
            abort_unless(in_array($action, ['check','install'], true), 422);
            $scenario = $request->post('scenario', 'empty');
            abort_unless(in_array($scenario, ['empty','occupied','unavailable'], true), 422);
            $message = match ($scenario) {
                'occupied'=>'演练：数据库内已有表，请切换到新的空库。现有数据保持不变。',
                'unavailable'=>'演练：连接失败，请核对数据库地址、端口及专属账号权限。',
                default=>'',
            };
            return response()->json(['ok'=>$message === '', 'message'=>$message], $message === '' ? 200 : 422, InstallerWeb::HEADERS);
        }
        $checks = array_map(static fn(string $title): array => [$title, true, ''], [
            'PHP 8.6 与所需扩展','Laravel 13 与 Composer 依赖','HTTPS 与 public/ 运行目录',
            '缓存、日志与会话目录','安全写入配置',
        ]);
        return response(InstallerWeb::page(true, $checks, $session->token(), 'https://inventory.example.com'), 200, InstallerWeb::HEADERS);
    }
}
