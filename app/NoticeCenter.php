<?php

declare(strict_types=1);

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException as Bad;
use Throwable;

/** Owner-only administration. No web action can create a delivery job or call a transport. */
final class NoticeCenter
{
    private static function owner(Request $r): object
    {
        abort_unless(GuestSubscriptions::supported(), 404);
        $user = Portal::account($r);
        abort_unless($user, 401);
        abort_unless(Portal::admin($r, $user) && Accounts::owner($user), 403);
        return $user;
    }

    private static function json(array $body, int $status = 200)
    {
        return response()->json($body, $status, ['Cache-Control' => 'private, no-store']);
    }

    private static function profile(object $user): array
    {
        try {
            $profile = $user->profile ? decrypt($user->profile) : [];
            return is_array($profile) ? $profile : [];
        } catch (Throwable) {
            return [];
        }
    }

    private static function templates(): array
    {
        $restock = Portal::settings()['notification_template'] ?? '';
        $price = json_decode((string) DB::table('settings')->where('k', 'notice_price_template')->value('val'), true);
        return [
            'restock' => is_string($restock) && trim($restock) !== '' ? $restock : NoticeConfig::TEMPLATES['restock'],
            'price' => is_string($price) && trim($price) !== '' ? $price : NoticeConfig::TEMPLATES['price'],
        ];
    }

    private static function state(): array
    {
        $baseline = Alerts::workerBaseline();
        return [
            'preview' => GuestSubscriptions::lab(), 'alerts_enabled' => config('app.alerts_enabled') === true,
            'monitor_enabled' => !empty(Portal::settings()['monitor_enabled']),
            'worker_ready' => $baseline !== null && GuestSubscriptions::workerReady(),
            'baseline' => $baseline, 'enabled' => Delivery::channels(), 'policy' => Delivery::policy(),
        ];
    }

    public function index(Request $r)
    {
        $user = self::owner($r);
        try {
            $state = self::state();
            $stored = Delivery::siteConfig();
            $profile = self::profile($user);
            $channels = [];
            foreach (array_keys(NoticeConfig::NAMES) as $code) {
                $channels[] = NoticeConfig::describe($code, $stored, $profile, in_array($code, $state['enabled'], true));
            }
            $list = NoticeQueue::listing($r->query(), $state);
            unset($state['baseline'], $state['enabled']);
            return self::json($state + $list + ['channels' => $channels, 'templates' => self::templates()]);
        } catch (Bad $e) {
            return self::json(['message' => $e->getMessage()], 422);
        } catch (Throwable) {
            return self::json(['message' => '无法读取通知配置或队列，请核对数据库和加密配置。'], 503);
        }
    }

    private static function code(array $data): string
    {
        $channel = $data['channel'] ?? '';
        if (!is_string($channel) || !isset(NoticeConfig::NAMES[$channel])) {
            throw new Bad('请选择有效渠道。');
        }
        return $channel;
    }

    private static function preview(#[\SensitiveParameter] array $data, object $user): array
    {
        $code = self::code($data);
        // Keep single-event requests compatible with cached clients.
        $selected = array_key_exists('kind', $data) ? $data['kind'] : 'restock';
        $kinds = is_array($selected) ? $selected : [$selected];
        if (!array_is_list($kinds) || !$kinds || count($kinds) > 2) {
            throw new Bad('请选择要预览的提醒。');
        }
        foreach ($kinds as $index => $kind) {
            if (!in_array($kind, ['restock', 'price'], true) || ($index && $kind === $kinds[0])) {
                throw new Bad('预览内容不正确。');
            }
        }
        $personal = isset(Delivery::PERSONAL[$code]);
        $scope = $data['scope'] ?? ($personal ? 'personal' : 'site');
        if (!$personal) {
            $scope = 'site';
        }
        if (!in_array($scope, ['site', 'personal'], true) || ($scope === 'site' && $kinds !== ['restock'])) {
            throw new Bad('全站补货提醒只通知公开套餐补货。要预览降价消息，请在个人渠道选择「个人订阅提醒」。');
        }
        $stored = NoticeConfig::merge($code, Delivery::siteConfig(), $data['fields'] ?? [], $data['clear'] ?? []);
        $profile = self::profile($user);
        $target = $data['target'] ?? '';
        if (!is_string($target) || strlen($target) > 254) {
            throw new Bad('临时收件信息格式不正确。');
        }
        $provided = $scope === 'personal' && trim($target) !== '';
        if ($provided) {
            $profile[Delivery::PERSONAL[$code]] = trim($target);
        }
        $enabled = in_array($code, Delivery::channels(), true);
        $check = NoticeConfig::describe($code, $stored, $profile, $enabled);
        $templates = NoticeConfig::templates($data['templates'] ?? [], self::templates());
        $id = $data['product_id'] ?? 0;
        if (!is_int($id) || $id < 0) {
            throw new Bad('请核对套餐编号。');
        }
        if ($id) {
            $product = DB::table('products')->whereNull('deleted_at')->find($id);
            $vendor = $product ? DB::table('vendors')->find($product->vendor_id) : null;
            if (!$vendor) {
                throw new Bad('套餐不存在或已移除。');
            }
        } else {
            $product = (object) ['id' => 1, 'pid' => '001', 'name' => '示例套餐', 'place' => '示例机房', 'cpu' => '2 核',
                'ram' => '4 GB', 'disk' => '60 GB', 'flow' => '1 TB', 'bandwidth' => '1 Gbps',
                'monthly' => '9.90', 'yearly' => '99.00', 'currency' => 'USD'];
            $vendor = (object) ['name' => '示例商家', 'coupon' => 'EXAMPLE'];
        }
        $checks = [$id ? '采用所选套餐资料' : '采用示例套餐，非实际事件'];
        $policy = Delivery::policy();
        $previews = [];
        foreach ($kinds as $kind) {
            $sample = clone $product;
            $title = $kind === 'price' ? '套餐降价提醒' : '套餐补货提醒';
            if ($kind === 'price') {
                $sample->old_price = '129.00';
                $sample->price = '99.00';
                $sample->period = '年付';
                $checks[] = '降价示例使用模拟年付价格 129 → 99，不检查个人设置的价格条件';
            }
            $previews[] = [
                'kind' => $kind, 'title' => $title,
                'body' => Alerts::render($templates[$kind], $sample, $vendor, (string) config('app.url')),
            ];
            if (!Delivery::permits($policy, $kind)) {
                $checks[] = '按当前设置，会跳过' . $title;
            }
        }
        $checks[] = $check['message'];
        if ($scope === 'personal') {
            $checks[] = '个人订阅提醒：只发给订阅该套餐且符合提醒条件的人';
            if ($check['configured']) {
                $who = $provided ? '临时收件信息' : '当前账号的收件信息';
                $checks[] = $who . ($check['personal_ready'] ? '格式正确' : '未填写或格式有误');
            }
        } elseif ($personal) {
            if (!$check['site_enabled']) {
                $checks[] = '全站补货提醒已关闭，不影响个人订阅提醒';
            } elseif ($check['configured']) {
                $checks[] = $check['site_ready'] ? '全站补货提醒的收件信息格式正确' : '请检查全站补货提醒的收件信息';
            }
        } else {
            $checks[] = '公共渠道只发送全站补货提醒，不发送个人订阅提醒';
        }
        if (!$enabled) {
            $checks[] = '渠道尚未启用';
        }
        $checks[] = '仅预览文案和检查格式，不验证凭据、不保存、不入队、不发送';
        return (is_array($selected) ? ['previews' => $previews] : $previews[0]) + [
            'simulation' => true, 'message' => '预览完成，未发送。', 'checks' => $checks,
            'configured' => $check['configured'], 'personal_ready' => $check['personal_ready'], 'site_ready' => $check['site_ready'],
        ];
    }

    private static function store(string $key, mixed $value): void
    {
        DB::table('settings')->updateOrInsert(['k' => $key],
            ['val' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    private static function channel(#[\SensitiveParameter] array $data): string
    {
        $code = self::code($data);
        $stored = Delivery::siteConfig();
        $enabled = Delivery::channels();
        $wasEnabled = in_array($code, $enabled, true);
        $save = $data['action'] === 'save';
        $on = $data['enabled'] ?? ($save ? $wasEnabled : null);
        if (!is_bool($on)) {
            throw new Bad('请检查启用状态。');
        }
        if ($save) {
            $keys = NoticeConfig::merge($code, $stored, $data['fields'] ?? [], $data['clear'] ?? []);
        } else {
            $keys = $stored;
        }
        $effective = Delivery::effective($keys);
        $disabled = [];
        $affected = in_array($code, ['tg', 'tg_channel'], true) ? ['tg', 'tg_channel'] : [$code];
        $next = array_unique([...$enabled, $code]);
        foreach ($affected as $item) {
            if (!in_array($item, $next, true)) {
                continue;
            }
            $valid = DeliveryTransport::valid($item, NoticeConfig::SAMPLE[$item] ?? '', $effective);
            if ($item === $code && $on && !$valid && (!$save || !$wasEnabled)) {
                throw new Bad('请先补齐必填配置，或关闭渠道后保存。');
            }
            if (!$valid || ($item === $code && !$on)) {
                $next = array_diff($next, [$item]);
                if (in_array($item, $enabled, true)) {
                    $disabled[] = NoticeConfig::NAMES[$item];
                }
            }
        }
        if ($save && $keys !== $stored) {
            $cipher = encrypt($keys);
            if (strlen($cipher) > 65535) {
                throw new Bad('加密配置过长，请缩短字段。');
            }
            DB::table('settings')->updateOrInsert(['k' => 'delivery_secrets'], ['val' => $cipher]);
        }
        self::store('channels', implode(',', array_intersect(array_keys(NoticeConfig::NAMES), $next)));
        return ($save ? '渠道配置已保存。' : ($on ? '渠道已启用。' : '渠道已停用。'))
            . ($disabled && $save ? '已停用：' . implode('、', $disabled) . '。' : '');
    }

    public function save(Request $r)
    {
        $user = self::owner($r);
        abort_unless($r->isJson(), 415);
        try {
            $raw = $r->getContent();
            if (strlen($raw) > 65536) {
                throw new Bad('提交内容过长。');
            }
            $data = json_decode($raw, true, 8);
            $action = $data['action'] ?? null;
            if (!is_array($data) || !in_array($action, ['save', 'toggle', 'preview', 'settings', 'retry', 'cancel'], true)) {
                throw new Bad('操作无效。');
            }
            if ($action === 'preview') {
                return self::json(self::preview($data, $user));
            }
            $message = DB::transaction(static function () use ($user, $data, $action): string {
                if ($action === 'cancel' || $action === 'retry') {
                    $message = NoticeQueue::change($data, self::state());
                    $detail = $data['queue'] . ' #' . $data['id'];
                } else {
                    // Serialize read-modify-write of the encrypted bundle, including first save.
                    DB::table('settings')->insertOrIgnore(['k' => 'channels', 'val' => '""']);
                    DB::table('settings')->where('k', 'channels')->lockForUpdate()->first();
                    if ($action === 'settings') {
                        $policy = $data['policy'] ?? null;
                        if (!Delivery::validPolicy($policy)) {
                            throw new Bad('请检查提醒开关、免打扰时段、有效期（5–30 分钟）及投递次数（1–3 次）。');
                        }
                        $templates = NoticeConfig::templates($data['templates'] ?? [], self::templates());
                        self::store('notice_policy', $policy);
                        self::store('notification_template', $templates['restock']);
                        self::store('notice_price_template', $templates['price']);
                        $detail = '通知策略及模板';
                        $message = '通知策略及模板已保存，全局投递开关未变。';
                    } else {
                        $message = self::channel($data);
                        $detail = self::code($data) . ' · ' . $message;
                    }
                }
                DB::table('audit')->insert(['actor' => 'uid:' . $user->id, 'action' => 'notice_' . $action,
                    'detail' => $detail, 'created_at' => now()]);
                return $message;
            }, 3);
            return self::json(['message' => $message]);
        } catch (Bad $e) {
            return self::json(['message' => $e->getMessage()], 422);
        } catch (Throwable) {
            return self::json(['message' => '通知操作失败，请核对站点配置和数据库。'], 503);
        }
    }
}
