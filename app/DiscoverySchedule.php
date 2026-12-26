<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** One opt-in, read-only catalogue feed per vendor. No writes to products or events. */
final class DiscoverySchedule
{
    public static function all(): array
    {
        $out = [];
        foreach (DB::table('discovery_sources')->orderBy('vendor_id')->get() as $row) {
            $items = json_decode($row->items, true, 12);
            $v=DB::table('vendors')->find($row->vendor_id);
            if(!$v)continue;
            $state = self::state((int)$row->vendor_id);
            $review = $state['note'] ?? '';
            $checked = max((int)strtotime($row->checked_at ?? ''), (int)($state['read'] ?? 0));
            $out[] = [
                'vendor_id' => (int) $row->vendor_id, 'url' => $row->url,
                'path' => $row->path, 'idField' => $row->id_field, 'nameField' => $row->name_field,
                'enabled' => (int) $row->enabled, 'checked_at' => $checked ? date('Y-m-d H:i:s', $checked) : null,
                'review'=>$review, 'message'=>trim($row->message.' '.$review), 'version'=>CatalogImport::version($v,$row),
                'items' => is_array($items) && array_is_list($items) ? CatalogImport::present($v,$items) : [],
            ];
        }
        return $out;
    }

    private static function field(mixed $raw, bool $required = false): string
    {
        if ($raw === null && !$required) {
            return '';
        }
        if (!is_string($raw) || strlen($raw) > 240) {
            throw new InvalidArgumentException('目录路径或字段名格式有误');
        }
        $raw = trim($raw);
        if (($required || $raw !== '') && !preg_match('/^[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+){0,15}$/uD', $raw)) {
            throw new InvalidArgumentException('请指定产品编号字段，路径用点分隔，例如 data.products');
        }
        return $raw;
    }

    private static function validateUrl(object $vendor, string $url): void
    {
        $domains = array_map('trim', explode(',', strtolower($vendor->domains)));
        $host = Monitor::target($url, $domains, 'json', '', true);
        if (!$host || !Discovery::cataloguePath($url)
            || ($vendor->adapter === 'bwh' && !in_array($host, [
                'bwh81.net', 'bwh88.net', 'bandwagonhost.com', 'www.bandwagonhost.com',
            ], true))) {
            throw new InvalidArgumentException('请使用该商家允许域名下的 HTTPS 公开 JSON 目录，不能填写购物车或操作链接');
        }
        // DNS and pinned public address checks are done immediately before each
        // GET, including redirects, by Discovery::scan -> Monitor::catalogue.
    }

    public static function save(int $id, array $fields): void
    {
        DB::transaction(static function () use ($id, $fields): void {
            $vendor = DB::table('vendors')->where('id', $id)->lockForUpdate()->first();
            if (!$vendor) {
                throw new InvalidArgumentException('未找到该商家');
            }
            $row = DB::table('discovery_sources')->where('vendor_id', $id)->lockForUpdate()->first();
            $fields += [
                'url' => $row->url ?? '', 'path' => $row->path ?? '', 'idField' => $row->id_field ?? 'id',
                'nameField' => $row->name_field ?? 'name', 'enabled' => $row->enabled ?? 0,
            ];
            if (!in_array($fields['enabled'], [true, false, 0, 1, '0', '1'], true) || !is_string($fields['url'])) {
                throw new InvalidArgumentException('请核对目录开关及地址');
            }
            $url = trim($fields['url']);
            $enabled = (int) $fields['enabled'];
            // An unchanged source can always be switched off after removing its domain.
            if (!$row || $enabled || $row->url !== $url) {
                self::validateUrl($vendor, $url);
            }
            $path = $fields['path'];
            if ($path === '$') {
                $path = '';
            } elseif (is_string($path) && str_starts_with($path, '$.')) {
                $path = substr($path, 2);
            }
            $source = [
                'url' => $url, 'path' => self::field($path),
                'id_field' => self::field($fields['idField'], true), 'name_field' => self::field($fields['nameField']),
            ];
            $changed = !$row || array_diff_assoc($source, (array) $row);
            if (!$changed && (int) $row->enabled === $enabled) {
                return;
            }
            $source += ['enabled' => $enabled, 'revision' => 1 + (int) ($row->revision ?? 0)];
            if ($changed) {
                self::write($id, []);
                $source += ['items' => '[]', 'checked_at' => null, 'next_at' => null, 'message' => '尚未读取目录'];
            }
            if ($row) {
                DB::table('discovery_sources')->where('vendor_id', $id)->update($source);
            } else {
                DB::table('discovery_sources')->insert(['vendor_id' => $id] + $source);
            }
        });
    }

    public static function refresh(int $id):array
    {
        $v=DB::table('vendors')->find($id);
        $s=DB::table('discovery_sources')->where('vendor_id',$id)->first();
        if(!$v||!$s)throw new InvalidArgumentException('请先保存商家目录设置');
        self::validateUrl($v,$s->url);
        $result=Discovery::scan($v,$s->url,$s->path,$s->id_field,$s->name_field);
        if(!$result['items']&&$result['message']!=='该商家目录当前为空'){
            throw new InvalidArgumentException($result['message'].'；保留上次目录');
        }
        $json=json_encode($result['items'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if(strlen($json)>3000000)throw new InvalidArgumentException('目录过大，请在商家设置中缩小范围');
        $changed=DB::table('discovery_sources')->where('vendor_id',$id)->where('revision',$s->revision)
            ->update(['revision'=>(int)$s->revision+1,'checked_at'=>now(),'items'=>$json,'message'=>$result['message']]);
        if(!$changed)throw new InvalidArgumentException('读取期间目录有更新，请刷新');
        return ['ok'=>true,'count'=>count($result['items']),'message'=>'已更新目录，尚未添加套餐'];
    }

    private static function key(int $id): string
    {
        // Not part of Portal::settings() defaults, so HTTP settings saves cannot write it.
        return '_catalog_schedule_v1_'.$id;
    }

    private static function state(int $id): array
    {
        $v = DB::table('settings')->where('k', self::key($id))->value('val');
        $state = json_decode((string)$v, true);
        return is_array($state) ? $state : [];
    }

    private static function write(int $id, array $state): void
    {
        DB::table('settings')->updateOrInsert(['k'=>self::key($id)], [
            'val'=>json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /** The source row serialises claims. The short lease also recovers from an interrupted process. */
    private static function claim(int $id, array $settings): ?array
    {
        return DB::transaction(static function () use ($id, $settings) {
            $v = DB::table('vendors')->where('id', $id)->where('enabled', 1)->lockForUpdate()->first();
            $s = DB::table('discovery_sources')->where('vendor_id', $id)->where('enabled', 1)->lockForUpdate()->first();
            if (!$v || !$s) {
                return null;
            }
            $state = self::state($id);
            $now = time();
            if (($state['lease'] ?? 0) > $now) {
                return null;
            }
            $plan = CatalogReview::plan($settings, $state, $s->checked_at, $now);
            if (!$plan['sync'] && !$plan['discover']) {
                // next_at is a hint only. Decreasing an interval must not be blocked by a previous deadline.
                $next = date('Y-m-d H:i:s', $plan['next']);
                if ($s->next_at !== $next) {
                    DB::table('discovery_sources')->where('vendor_id', $id)->update(['next_at'=>$next]);
                }
                return null;
            }
            $state['claim'] = bin2hex(random_bytes(12));
            $state['lease'] = $now + 120;
            self::write($id, $state);
            return [$v, $s, $plan, $state['claim']];
        }, 3);
    }

    public static function tick(): array
    {
        $stats = ['checked'=>0, 'failed'=>0, 'skipped'=>0, 'new'=>0, 'reviewed'=>0, 'differences'=>0];
        if (PHP_SAPI !== 'cli') {
            return $stats;
        }
        $settings = Portal::settings();
        if (empty($settings['monitor_enabled'])) {
            return $stats;
        }
        $ids = DB::table('discovery_sources')->where('enabled', 1)->orderBy('vendor_id')->pluck('vendor_id');
        foreach ($ids as $id) {
            $id = (int)$id;
            $job = self::claim($id, $settings);
            if (!$job) {
                continue;
            }
            [$vendor, $s, $plan, $claim] = $job;
            $review = null;
            $json = null;
            $success = false;
            try {
                // Both clocks share a single response; never hold a DB lock during network I/O.
                self::validateUrl($vendor, $s->url);
                $result = Discovery::scan($vendor, $s->url, $s->path, $s->id_field, $s->name_field);
                $success = $result['items'] !== [] || $result['message'] === '该商家目录当前为空';
                if ($success && $plan['discover']) {
                    $json = json_encode($result['items'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    if (strlen($json) > 3000000) {
                        throw new InvalidArgumentException('目录过大');
                    }
                }
                if ($success && $plan['sync']) {
                    $products = DB::table('products')->where('vendor_id', $id)->whereNull('deleted_at')
                        ->whereIn('pid', array_column($result['items'], 'pid'))->orderBy('id')->get();
                    $review = CatalogReview::compare($result['items'], $products);
                }
            } catch (Throwable) {
                $result = ['items'=>[], 'message'=>'无法读取目录，请核对商家域名及配置'];
                $success = false;
            }
            $ok = DB::transaction(static function () use ($id, $s, $claim, $vendor, $success, $plan, $settings,
                $result, $review, $json) {
                $v = DB::table('vendors')->where('id', $id)->lockForUpdate()->first();
                $current = DB::table('discovery_sources')->where('vendor_id', $id)->lockForUpdate()->first();
                $state = self::state($id);
                if (($state['claim'] ?? null) !== $claim) {
                    return false;
                }
                unset($state['claim'], $state['lease']);
                if (!$current || !$current->enabled || $v != $vendor || $current->revision !== $s->revision) {
                    self::write($id, $state);
                    return false;
                }
                $now = time();
                $change = [];
                if ($plan['discover']) {
                    $state['scan'] = $now;
                    $change['message'] = mb_substr($result['message'].($success ? '' : '；保留上次候选。'), 0, 500);
                    if ($success) {
                        $state['read'] = $now;
                        // A no-op poll must not invalidate a user's pending bulk selection.
                        if ($json !== $current->items) {
                            $change += ['items'=>$json, 'checked_at'=>date('Y-m-d H:i:s', $now),
                                'revision'=>(int)$current->revision + 1];
                        }
                    }
                }
                if ($plan['sync']) {
                    $state['sync'] = $now;
                    $state['note'] = date('Y-m-d H:i', $now).' '.($review['message'] ?? '配置与价格核对失败，未修改套餐。');
                }
                $next = CatalogReview::plan($settings, $state, $current->checked_at, $now)['next'];
                $change['next_at'] = date('Y-m-d H:i:s', $next);
                DB::table('discovery_sources')->where('vendor_id', $id)->update($change);
                self::write($id, $state);
                return true;
            }, 3);
            if (!$ok) {
                $stats['skipped']++;
                continue;
            }
            $stats['checked']++;
            $stats['failed'] += (int)!$success;
            $stats['reviewed'] += $review['matched'] ?? 0;
            $stats['differences'] += $review['different'] ?? 0;
            if ($plan['discover']) {
                foreach ($result['items'] as $item) {
                    $stats['new'] += (int)!$item['known'];
                }
            }
        }
        return $stats;
    }
}
