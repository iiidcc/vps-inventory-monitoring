<?php

declare(strict_types=1);

namespace App;

use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * The preview has no notification transport/outbox. Neither an unknown nor a
 * baseline creates an event. Only scheduled production sweeps can pass a batch.
 */
final class Monitor
{
    private const BWH = ['bwh81.net', 'bwh88.net', 'bandwagonhost.com', 'www.bandwagonhost.com'];
    private const MAX_BYTES = 2_097_152;
    private static ?\WeakMap $parallel = null;

    private static function result(?int $stock, string $reason): array
    {
        return compact('stock', 'reason');
    }

    /** A vendor allow-list is an exact list, never a suffix or wildcard. */
    public static function target(string $url, array $domains, string $adapter, string $pid, bool $initial): ?string
    {
        if (strlen($url) > 2048 || !preg_match('~^https://([a-z0-9.-]+)(?::443)?(?:[/?]|$)~i', $url, $m)
            || preg_match('~[\x00-\x20\x7F\\\\#]~', $url)) {
            return null;
        }
        $host = strtolower($m[1]);
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z]{2,63}$/D', $host)
            || preg_match('/\.(?:internal|local|localhost|arpa|onion|home)$/D', $host)
            || !in_array($host, $domains, true)) {
            return null;
        }
        $u = parse_url($url);
        if (!$u || strtolower($u['host'] ?? '') !== $host || isset($u['user']) || isset($u['pass'])) {
            return null;
        }
        if (!in_array($adapter, ['bwh', 'whmcs'], true)) {
            return in_array($adapter, ['json', 'html'], true) ? $host : null;
        }
        $path = $u['path'] ?? '';
        if ($adapter === 'bwh' && (!in_array($host, self::BWH, true) || $path !== '/cart.php')) {
            return null;
        }
        if (!preg_match('~^/(?:[a-z0-9_-]+/)*cart\.php$~iD', $path) || !preg_match('/^[1-9]\d*$/D', $pid)) {
            return null;
        }
        $query = $u['query'] ?? '';
        // Reject duplicate fields rather than relying on conflicting parsers.
        if (preg_match('/[%\[\];]/', $query) || preg_match_all('/(?:^|&)a=/', $query) !== 1
            || preg_match_all('/(?:^|&)pid=/', $query) > 1) {
            return null;
        }
        parse_str($query, $q);
        if (($q['a'] ?? '') === 'add' && ($q['pid'] ?? '') === $pid) {
            return $host;
        }
        return !$initial && ($q['a'] ?? '') === 'confproduct' && ($q['pid'] ?? $pid) === $pid ? $host : null;
    }

    public static function publicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false
            && (int) explode('.', $ip, 2)[0] < 224 && !str_starts_with($ip, '192.88.99.');
    }

    /** No expression language, database-supplied regex, or executable PHP. */
    public static function classify(string $adapter, int $code, string $body, array $rule = []): array
    {
        if ($code !== 200 || trim($body) === '' || strlen($body) > self::MAX_BYTES) {
            return self::result(null, 'HTTP ' . $code . ' 或响应正文无效');
        }
        if ($adapter === 'json') {
            if (!is_string($rule['path'] ?? null) || !preg_match('/^[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*$/D', $rule['path'])
                || !is_scalar($rule['in'] ?? null) || !is_scalar($rule['out'] ?? null) || $rule['in'] === $rule['out']) {
                return self::result(null, 'JSON 规则需要路径和两个不同的值');
            }
            try {
                $value = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return self::result(null, '无效 JSON 响应');
            }
            foreach (explode('.', $rule['path']) as $key) {
                if (!is_array($value) || !array_key_exists($key, $value)) {
                    return self::result(null, 'JSON 中缺少指定字段');
                }
                $value = $value[$key];
            }
            return match ($value) {
                $rule['in'] => self::result(1, 'JSON 匹配有货值'),
                $rule['out'] => self::result(0, 'JSON 匹配缺货值'),
                default => self::result(null, 'JSON 字段不匹配已知库存值'),
            };
        }
        if (!in_array($adapter, ['bwh', 'whmcs', 'html'], true) || !mb_check_encoding($body, 'UTF-8')) {
            return self::result(null, '不支持的适配器或字符编码');
        }
        // HTML5 parser, string only: no browser, network, external DTD or script execution.
        $doc = HTMLDocument::createFromString($body, LIBXML_NOERROR | LIBXML_COMPACT, 'UTF-8');
        foreach ($doc->querySelectorAll('script,style,noscript,template,[hidden],[aria-hidden="true"]') as $node) {
            $node->remove();
        }
        $text = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $doc->documentElement->textContent));
        if ($text === '' || preg_match('~just a moment|verify you are human|access denied|too many requests|bad gateway|service unavailable|checking your browser|人机验证~iu', $text)
            || $doc->querySelector('form#challenge-form, .g-recaptcha, .cf-turnstile')) {
            return self::result(null, '非产品响应或需人工验证');
        }
        if ($adapter === 'html') {
            if (!is_string($rule['in'] ?? null) || !is_string($rule['out'] ?? null)
                || trim($rule['in']) === '' || trim($rule['out']) === '') {
                return self::result(null, 'HTML 规则需要完整的有货和缺货文本');
            }
            $in = mb_stripos($text, trim($rule['in'])) !== false;
            $out = mb_stripos($text, trim($rule['out'])) !== false;
            if ($in === $out) {
                return self::result(null, $in ? '有货与缺货证据冲突' : '未匹配库存文本');
            }
            return self::result((int) $in, $in ? '命中有货文本' : '命中缺货文本');
        }
        $pattern = '~^\s*(?:out\s+of\s+stock|sold\s+out)[.!]?\s*$~iu';
        $out = preg_match($pattern, $text) || stripos($text, 'we are currently out of stock on this plan') !== false;
        $gone="~^(?:the )?(?:requested )?(?:product (?:not found|(?:does not|doesn't) exist|is no longer available)|invalid product (?:id|selection))[.!]?$~iD";
        if($adapter==='bwh'){
            $marker=is_string($rule['out']??null)?trim($rule['out']):'';
            if(($marker!=='' && mb_stripos($text,$marker)!==false)
                || preg_match('~\b(?:out of stock|sold out)\b|已售罄|暂时缺货~iu',$text)){
                return self::result(0,'商家明确显示缺货');
            }
        }
        if($adapter==='bwh' && preg_match($gone,trim($text)))$out=true;
        foreach ($doc->querySelectorAll('h1,h2,h3,h4,.errorbox,.alert-danger') as $box) {
            if (preg_match($pattern, $box->textContent) || ($adapter==='bwh' && preg_match($gone,trim($box->textContent)))) {
                $out = true;
                break;
            }
        }
        if($adapter==='bwh' && $out)return self::result(0,'商家明确显示缺货');
        foreach ($doc->querySelectorAll('form[action]') as $form) {
            $cycle=$form->querySelector('select[name="billingcycle"]:not([disabled]),input[name="billingcycle"]:not([disabled])');
            // A fixed-term offer can have a normal order form without a cycle picker.
            $fixed=$adapter==='bwh' && !$form->querySelector('[name="billingcycle"]')
                && $form->querySelector('button[type="submit"]:not([disabled]),input[type="submit"]:not([disabled]),button:not([type]):not([disabled])');
            if (preg_match('/[?&]a=confproduct(?:&|$)/i', (string) $form->getAttribute('action'))
                && ($adapter === 'whmcs' || preg_match('~Product Configuration|Configure (?:Your )?Product|配置产品~iu',$text))
                && ($cycle || $fixed)) {
                if($adapter==='bwh' && isset($rule['_requested_pid'])){
                    $query=(string)parse_url($form->getAttribute('action'),PHP_URL_QUERY);
                    parse_str($query,$fields);
                    $ids=isset($fields['pid'])?[$fields['pid']]:[];
                    foreach($form->querySelectorAll('input[name="pid"][value]') as $field)$ids[]=$field->getAttribute('value');
                    foreach($ids as $id){
                        if(!is_string($id)||!preg_match('/^[1-9][0-9]*$/D',$id))return self::result(null,'产品编号不明确');
                        if($id!==$rule['_requested_pid'])return self::result(0,'原编号已不可购，配置页显示其他编号');
                    }
                }
                return $out ? self::result(null, '有货与缺货证据冲突') : self::result(1, $cycle?'产品配置表单及付款周期有效':'固定周期购买页有效');
            }
        }
        return $out ? self::result(0, '商家明确显示缺货') : self::result(null, '未取得可靠的产品库存证据');
    }

    /** Public catalogues share the inventory transport, never its cart cookies. */
    public static function catalogue(object $vendor, string $url, ?RunMeter $meter=null): array
    {
        $hosts = array_map('trim', explode(',', strtolower((string) $vendor->domains)));
        if (($vendor->adapter ?? '') === 'bwh') {
            $hosts = array_intersect($hosts, self::BWH);
        }
        $until = microtime(true) + min(20, max(2, (int) ($vendor->timeout_sec ?? 10)));
        return self::fetch($url, $hosts, 'json', '', [], $until, true, $meter, (int)($vendor->id??0));
    }

    private static function fetch(
        string $url, array $hosts, string $adapter, string $pid, array $rule, float $until, bool $catalogue = false,
        ?RunMeter $meter=null, int $vendorId=0, int $retry=0, bool $confirm=false
    ): array
    {
        // A fresh, in-memory cookie jar for each product and confirmation. All
        // redirects are inspected *before* making the next GET, never auto-followed.
        $ch = curl_init();
        if (!$ch) {
            return self::result(null, '无法初始化 HTTPS 请求');
        }
        for ($hop = 0; $hop <= 4; $hop++) {
            $host = self::target($url, $hosts, $adapter, $pid, $hop === 0);
            if (!$host) {
                return self::result(null, '目标或跳转不在商家允许范围内');
            }
            if ($catalogue && !Discovery::cataloguePath($url)) {
                return self::result(null, '请使用公开的 JSON 文件或产品目录地址，不接受购物车、操作链接或非目录参数');
            }
            $ips = @gethostbynamel($host . '.');
            if (!$ips) {
                return self::result(null, 'DNS 解析失败');
            }
            foreach ($ips as $ip) {
                if (!self::publicIp($ip)) {
                    return self::result(null, '目标包含非公网地址');
                }
            }
            $ms = (int) (($until - microtime(true)) * 1000);
            if ($ms <= 0) {
                return self::result(null, '请求超时');
            }
            $body = '';
            $large = false;
            $options = [
                CURLOPT_URL => $url,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROXY => '',
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]],
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_TIMEOUT_MS => $ms,
                CURLOPT_CONNECTTIMEOUT_MS => min(4000, $ms),
                CURLOPT_ENCODING => '',
                CURLOPT_USERAGENT => 'VPS-Inventory-Monitor/2.0',
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$large): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                        $large = true;
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ];
            if ($catalogue) {
                $options[CURLOPT_HTTPGET] = true;
                $options[CURLOPT_HTTPHEADER] = ['Accept: application/json'];
            } else {
                $options[CURLOPT_COOKIEFILE] = '';
            }
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $options[CURLOPT_PROTOCOLS_STR] = 'https';
            }
            if (!curl_setopt_array($ch, $options)) {
                return self::result(null, '无法配置 HTTPS 请求');
            }
            $error=-1;
            $code=0;
            $started=hrtime(true);
            try {
                $meter?->starting($vendorId);
                $error=self::transfer($ch);
                if($error===0)$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
            } finally {
                if($meter){
                    // libcurl time excludes parsing and time spent running other fibres after transfer.
                    $us=defined('CURLINFO_TOTAL_TIME_T')?(int)curl_getinfo($ch,CURLINFO_TOTAL_TIME_T):0;
                    if($us<=0)$us=(int)((hrtime(true)-$started)/1000);
                    if($catalogue||$adapter==='bwh'){
                        $t=static fn(int $key)=>(int)round(1e6*(float)curl_getinfo($ch,$key));
                        $meter->trace($vendorId,$host,$catalogue,$hop,$retry,$us,$code,$error,
                            $t(CURLINFO_CONNECT_TIME),
                            defined('CURLINFO_APPCONNECT_TIME_T')?(int)curl_getinfo($ch,CURLINFO_APPCONNECT_TIME_T):0,
                            $t(CURLINFO_STARTTRANSFER_TIME));
                    }
                    $meter->http($vendorId,$catalogue,$us,$code,$error,$hop,$retry,$confirm);
                }
            }
            if ($error !== 0) {
                return self::result(null, $large ? '响应过大' : '网络错误 ' . $error);
            }
            if (in_array($code, [301, 302, 303, 307, 308], true)) {
                $url = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                if(!$catalogue && $adapter==='bwh' && preg_match('~[?&]pid=([1-9][0-9]*)(?:&|$)~D',$url,$to)
                    && $to[1]!==$pid && self::target($url,$hosts,$adapter,$to[1],false)){
                    return self::result(0,'原编号已不可购，跳转至其他编号');
                }
                continue;
            }
            if ($catalogue) {
                return $code === 200 ? ['body' => $body] : self::result(null, '目录服务返回 HTTP ' . $code);
            }
            if($adapter==='bwh' && $hop===0 && in_array($code,[404,410],true)){
                return self::result(0,'原编号购买页不存在，按缺货处理');
            }
            $rule['_requested_pid']=$pid;
            $classified = self::classify($adapter, $code, $body, $rule);
            if ($classified['stock'] === 1 && !empty($rule['prices'])) {
                $classified['prices'] = PriceWatch::extract($adapter, $body, $rule, $rule['_currency']);
            }
            return $classified;
        }
        return self::result(null, '跳转次数超过上限');
    }

    private static function probe(object $product, object $vendor, float $until, ?RunMeter $meter=null, bool $confirm=false): array
    {
        $adapter = $vendor->adapter;
        $pid = (string) $product->pid;
        $url = trim((string) $product->vurl);
        $hosts = array_map('trim', explode(',', strtolower((string) $vendor->domains)));
        if (in_array($adapter, ['bwh', 'whmcs'], true)) {
            parse_str((string) parse_url((string) $product->buy, PHP_URL_QUERY), $q);
            if (isset($q['pid']) && $q['pid'] !== $pid) {
                return self::result(null, '购买链接产品编号不一致');
            }
        }
        $raw = trim((string) $product->rule_json);
        if ($raw === '' || preg_match('/^\{\s*\}$/D', $raw)) {
            $raw = trim((string) $vendor->rule_json);
        }
        $rule = json_decode($raw ?: '{}', true);
        if (!is_array($rule)) {
            return self::result(null, '监控规则格式有误');
        }
        $rule['_currency'] = (string) ($product->currency ?? 'USD');
        $retries = max(0, min(2, (int) $vendor->retries));
        $dual=!$confirm && $retries>0 && $meter?->dualCart($vendor,$product);
        if($dual && $meter->prefer81((int)$vendor->id)){
            // Same two sanctioned endpoints, reversed order. No mutation of product or affiliate URL.
            $url='https://bwh81.net/cart.php?a=add&pid='.$pid;
            $meter->switch81((int)$vendor->id);
        }
        for ($n = 0; ; $n++) {
            $deadline = min($until, microtime(true) + min(20, max(2, (int) $vendor->timeout_sec)));
            // Bound only the first dual-route attempt. Reserve the existing
            // retry for a transport error, not for an ambiguous HTTP result.
            if($dual && $n===0)$deadline=min($deadline,microtime(true)+5);
            $result = self::fetch($url, $hosts, $adapter, $pid, $rule, $deadline, false, $meter, (int)$vendor->id, $n, $confirm);
            if ($n >= $retries || microtime(true) + 1 >= $until || !in_array($result['reason'], [
                'DNS 解析失败', '网络错误 6', '网络错误 7', '网络错误 28', '请求超时',
            ], true)) {
                return $result;
            }
            if ($adapter === 'bwh' && preg_match('~^https://(bwh81|bwh88)\.net/cart\.php\?a=add&pid=\d+$~D', $url, $m)) {
                $alt = $m[1] === 'bwh88' ? 'bwh81.net' : 'bwh88.net';
                if (in_array($alt, $hosts, true)) {
                    $url = 'https://' . $alt . '/cart.php?a=add&pid=' . $pid;
                }
            }
            usleep(400_000 * (1 + $n));
        }
    }

    public static function stale(array|object $product, int $interval = 300): bool
    {
        $date = ((array) $product)['last_success_at'] ?? null;
        return !$date || strtotime((string) $date) < time() - max(900, 3 * $interval);
    }

    public static function transition(?int $old, array $first, ?array $second): array
    {
        if ($old === 0 && $first['stock'] === 1) {
            if (($second['stock'] ?? null) !== 1) {
                return self::result(null, '补货复核未通过，保留上次可信库存');
            }
            $confirmed = self::result(1, '二次确认有货');
            if (isset($first['prices'], $second['prices'])) {
                $confirmed['prices'] = array_intersect_assoc($first['prices'], $second['prices']);
            }
            return $confirmed;
        }
        return $first;
    }

    /** Hold only a connection-scoped advisory lock during I/O, not row locks. */
    private static function locked(string $key, callable $work, array $busy): array
    {
        $db = DB::connection();
        $pdo = $db->getPdo();
        $key = 'vps-preview:' . substr(hash('sha256', $db->getDatabaseName() . ':' . $key), 0, 40);
        $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([$key]);
        $granted = (int) $lock->fetchColumn();
        $lock->closeCursor();
        if ($granted !== 1) {
            return $busy;
        }
        try {
            return $work();
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
        }
    }

    public static function run(int $id, bool $preview = false): array
    {
        return self::measure($id, $preview, null);
    }

    private static function measure(int $id, bool $preview, ?Alerts $batch, ?object $job = null): array
    {
        return self::locked('product:' . $id, static function () use ($id, $preview, $batch, $job): array {
            $product = DB::table('products')->where('id', $id)->whereNull('deleted_at')->first();
            if ($product && $job && (int) $product->vendor_id !== (int) $job->vendor_id) {
                return self::result(null, '商家归属已变，下轮重新调度') + ['skipped' => true];
            }
            $vendor = $product ? DB::table('vendors')->where('id', $product->vendor_id)->first() : null;
            if (!$vendor || (!$preview && (!$vendor->enabled || !$vendor->monitor || !$product->enabled || !$product->monitor))) {
                return self::result(null, '未启用监控或记录不存在') + ['skipped' => true];
            }
            $start = microtime(true);
            $until = $start + (PHP_SAPI === 'cli' ? 60 : 23);
            if(isset($job->roundEnd)) $until = min($until, $job->roundEnd);
            $old = $product->stock === null ? null : (int) $product->stock;
            if ($job && ($job->expected != $product || $job->supplier != $vendor)) {
                return self::result(null,'读取目录期间配置有变，稍后重试')+['skipped'=>true];
            }
            if ($job?->same) {
                $result=self::result($old, '目录与上次购买页库存一致');
            } else {
                try {
                    $first = self::probe($product, $vendor, $until, $job->meter??null);
                    $second = null;
                    if ($old === 0 && $first['stock'] === 1 && microtime(true) + 1 < $until) {
                        usleep(900_000);
                        $second = self::probe($product, $vendor, $until, $job->meter??null, true);
                    }
                    $result = self::transition($old, $first, $second);
                } catch (\UnderflowException $interrupted) {
                    throw $interrupted;
                } catch (Throwable) {
                    $result = self::result(null, '解析或网络组件异常');
                }
            }
            if ($preview) {
                return $result;
            }
            $duration = (int) round((microtime(true) - $start) * 1000);
            $cfg=$job->config??Portal::settings();
            // A scheduled job already has the sweep's subscription snapshot, including guests.
            $sub=$job->subscribed??($cfg['tier_enabled'] && (
                DB::table('subscriptions')->where('product_id',$id)->exists()
                || (class_exists(GuestSubscriptions::class) && (GuestSubscriptions::counts()[$id]??0)>0)
            ));
            return DB::transaction(static function () use ($id, $product, $vendor, $result, $old, $duration, $batch, $cfg, $sub): array {
                $fresh = DB::table('products')->where('id', $id)->lockForUpdate()->first();
                $supplier = DB::table('vendors')->where('id', $vendor->id)->lockForUpdate()->first();
                if ($product != $fresh || $vendor != $supplier) {
                    return self::result(null, '检测期间配置有变，已忽略旧结果') + ['skipped' => true];
                }
                $now = date('Y-m-d H:i:s');
                $stock = $result['stock'];
                $failures = $stock === null ? min(240, 1 + (int) $product->failures) : 0;
                [, $delay] = TierPolicy::plan($cfg,(int)$vendor->interval_sec,$stock??$old,!empty($product->hot),$sub,$failures);
                $update = [
                    'checked_at' => $now, 'reason' => $result['reason'], 'failures' => $failures,
                    'next_at' => date('Y-m-d H:i:s', time() + $delay),
                ];
                if ($stock !== null) {
                    $update += ['last_success_at' => $now, 'stock' => $stock];
                }
                DB::table('products')->where('id', $id)->update($update);
                $entry = ['product_id' => $id, 'stock' => $stock, 'created_at' => $now];
                DB::table('checks')->insert($entry + ['reason' => $result['reason'], 'duration_ms' => $duration]);
                if ($stock === 1 && !empty($result['prices'])) {
                    PriceWatch::record($product, $vendor, $result['prices'], $now, $batch, $delay);
                }
                if ($stock !== null && $old !== null && $stock !== $old) {
                    $event = $entry + ['old_stock' => $old];
                    if ($batch && $old === 0 && $stock === 1) {
                        // The event and its deduplicated intent share one transaction.
                        // External I/O is confined to a separate CLI delivery worker.
                        $batch->restocked(DB::table('events')->insertGetId($event), $product, $vendor);
                    } else {
                        DB::table('events')->insert($event);
                    }
                }
                return $result;
            }, 3);
        }, self::result(null, '该套餐正在检测') + ['skipped' => true]);
    }

    /** Only the HTTPS transfer can suspend. Parsing and commits stay sequential. */
    private static function transfer(object $ch): int
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber && isset(self::$parallel[$fiber])) {
            return \Fiber::suspend($ch);
        }
        return curl_exec($ch) === false ? (curl_errno($ch) ?: -1) : 0;
    }

    /** Round-robin lanes; never put two products of one vendor in a wave. */
    private static function waves(iterable $rows, int $limit): \Generator
    {
        $lanes = [];
        foreach ($rows as $row) {
            if ($limit === 1) {
                yield [$row];
                continue;
            }
            ($lanes[$row->vendor_id] ??= new \SplQueue())->enqueue($row);
        }
        while ($lanes) {
            $wave = [];
            $keys = array_slice(array_keys($lanes), 0, $limit);
            foreach ($keys as $key) {
                $lane = $lanes[$key];
                unset($lanes[$key]);
                $wave[] = $lane->dequeue();
                if (!$lane->isEmpty()) {
                    $lanes[$key] = $lane;
                }
            }
            yield $wave;
        }
    }

    private static function measureJob(object $job,?Alerts $batch):array
    {
        $result=self::measure((int)$job->id,false,$batch,$job);
        if(!empty($job->watch) && empty($result['skipped']) && isset($result['stock'])){
            $job->meter->watched((int)$job->vendor_id);
        }
        $job->meter?->product((int)$job->vendor_id,(bool)$job->same,$result);
        return $result;
    }

    /** No subprocess or environment inheritance. Transactions never overlap. */
    private static function wave(array $rows, ?Alerts $batch): array
    {
        if (count($rows) === 1) {
            return [self::measureJob($rows[0],$batch)];
        }
        $multi = curl_multi_init();
        self::$parallel ??= new \WeakMap();
        $pending = $results = [];
        $advance = static function (\Fiber $fiber, ?int $code = null) use ($multi, &$pending, &$results): void {
            $handle = $code === null ? $fiber->start() : $fiber->resume($code);
            if ($fiber->isTerminated()) {
                $results[] = $fiber->getReturn();
                return;
            }
            $pending[spl_object_id($handle)] = [$fiber, $handle];
            if (curl_multi_add_handle($multi, $handle) !== CURLM_OK) {
                throw new \RuntimeException('无法调度并发检测');
            }
        };
        try {
            foreach ($rows as $row) {
                $fiber = new \Fiber(static fn () => self::measureJob($row,$batch));
                self::$parallel[$fiber] = true;
                $advance($fiber);
            }
            while ($pending) {
                if (curl_multi_exec($multi, $running) !== CURLM_OK) {
                    throw new \RuntimeException('并发请求中断');
                }
                $changed = false;
                while ($info = curl_multi_info_read($multi)) {
                    $handle = $info['handle'];
                    $key = spl_object_id($handle);
                    [$fiber] = $pending[$key];
                    unset($pending[$key]);
                    curl_multi_remove_handle($multi, $handle);
                    $advance($fiber, (int) $info['result']);
                    $changed = true;
                }
                if (!$changed && $pending && curl_multi_select($multi, 0.2) < 0) {
                    usleep(10_000);
                }
            }
            return $results;
        } finally {
            foreach ($pending as [$fiber, $handle]) {
                curl_multi_remove_handle($multi, $handle);
                // Unwind advisory-lock finally blocks now, not at garbage collection.
                if ($fiber->isSuspended()) {
                    try {
                        $fiber->throw(new \UnderflowException('检测批次中断'));
                    } catch (\UnderflowException) {
                        // No partial classification or event is committed.
                    }
                }
            }
            $pending = [];
        }
    }

    public static function sweep(bool $force=false,?RunMeter $meter=null,bool $record=false):array
    {
        $stats = ['checked'=>0,'available'=>0,'sold'=>0,'unknown'=>0,'skipped'=>0];
        return self::locked('sweep',static function()use($force,$stats,$meter,$record):array {
            $work=static fn(?RunMeter $m)=>self::sweepLocked($force,$stats,$m);
            if(!$record)return $work($meter);
            $mode=$force?'calibrate':'scheduled';
            return Jobs::record('inventory',static fn()=>RunHistory::track($mode,$work));
        },$stats+['busy'=>true]);
    }

    // The shell checks before and after PHP. While PHP is resident reserve
    // another 224 MiB for the host (the normal start floor minus ~64 MiB RSS).
    // Never wait for recovery inside the worker or while holding its lock.
    private static function pressure():bool
    {
        $mem=@file_get_contents('/proc/meminfo');
        $load=@file_get_contents('/proc/loadavg');
        if(!preg_match('/^MemAvailable:\s+(\d+)\s+kB/m',(string)$mem,$m)
            || (int)$m[1]<224*1024 || !preg_match('/^(\d+\.\d+)\s/',(string)$load,$l)
            || (float)$l[1]>=3)return true;
        foreach(['memory'=>10,'io'=>25] as $kind=>$limit){
            $path='/proc/pressure/'.$kind;
            if(!file_exists($path))continue;
            if(!preg_match('/^some avg10=(\d+\.\d+)\s/',(string)@file_get_contents($path),$p)
                || (float)$p[1]>=$limit)return true;
        }
        return false;
    }

    private static function runCarts(array $jobs,int $width,?Alerts $batch,array &$stats,
        ?callable $admit,array $last=[]):void
    {
        $draining=false;
        foreach(self::waves($jobs,$width) as $wave){
            if($admit){
                if($draining || !$admit($wave,true)){
                    $draining=true;
                    foreach($wave as $row){
                        $row->meter->defer((int)$row->vendor_id);
                        ++$stats['deferred'];
                    }
                    continue;
                }
                // Leave time to persist results before the next minute.
                $end=microtime(true)+max(0,56-$wave[0]->meter->elapsed()/1000);
                foreach($wave as $row)$row->roundEnd=$end;
            }else{
                // Manual checks and initial calibration retain the old pacing.
                $notBefore=0;
                foreach($wave as $row)$notBefore=max($notBefore,($last[$row->vendor_id]??0)+2);
                $delay=$notBefore-microtime(true);
                if($delay>0)usleep((int)($delay*1_000_000));
            }
            foreach(self::wave($wave,$batch) as $result){
                if(!empty($result['skipped'])){
                    ++$stats['skipped'];
                    continue;
                }
                ++$stats['cart_products'];
                ++$stats['checked'];
                ++$stats[match($result['stock']){1=>'available',0=>'sold',default=>'unknown'}];
            }
            if(!$admit)foreach($wave as $row)$last[$row->vendor_id]=microtime(true);
        }
    }

    private static function sweepLocked(bool $force,array $stats,?RunMeter $meter):array
    {
        $batch=$force?null:Alerts::begin();
        $baseline=$force || (bool)$batch?->calibrating();
        $scheduled=PHP_SAPI==='cli' && !$baseline && $meter!==null;
        $budget=$scheduled?getenv('INVENTORY_BUDGET'):false;
        $limited=in_array($budget,['eco','normal'],true);
        $width=$budget!=='eco' && PHP_SAPI==='cli' && function_exists('curl_multi_init') && function_exists('curl_multi_exec')
            ? min(4,max(1,(int)config('app.vendor_parallelism',1))) : 1;
        $stats['deferred']=0;
        [$patrol,$jobs,$screen]=InventoryPlan::prepare(Portal::settings(),$baseline,$baseline,$stats,$meter);

        // One clock, one vendor pacing history, and one pressure latch cover
        // both patrol and ordinary work. A deferred item gets no synthetic check.
        $stressed=false;
        $catchUp=true;
        $admit=$scheduled?static function(array $wave,bool $cart=false)
            use($meter,$budget,$limited,&$stressed,&$catchUp):bool{
            if($stressed)return false;
            $watch=$wave[0]->watch;
            $limit=($watch || $budget!=='eco')?45000:42000;
            $gap=0;
            foreach($wave as $row)$gap=max($gap,$meter->gapMicros((int)$row->vendor_id));
            $start=$meter->elapsed()+$gap/1000;
            if($start>=$limit){
                // With a permanently full patrol, an overdue ordinary wave
                // may use the tail, never displacing a patrol or bypassing PSI.
                if(!$cart || $watch || !$catchUp || $wave[0]->at>time()-300 || $start>=49000)return false;
                $catchUp=false;
                $limit=49000;
            }
            if($gap>0)usleep($gap);
            if($limited && self::pressure()){
                $stressed=true;
                return false;
            }
            return $meter->elapsed()<$limit;
        }:null;
        self::runCarts($patrol,$width,$batch,$stats,$admit);
        [$same,$due,$last]=InventoryPlan::screen($jobs,$screen,$stats,$meter,$admit);
        foreach($same as $i=>$job){
            if($scheduled && ($stressed || $meter->elapsed()>=50000
                || ($limited && $i%8===0 && ($stressed=self::pressure())))){
                $meter->defer((int)$job->vendor_id);
                ++$stats['deferred'];
                continue;
            }
            $result=self::measureJob($job,null);
            if(!empty($result['skipped'])){
                ++$stats['skipped'];
                continue;
            }
            ++$stats['screened'];
            ++$stats['checked'];
            ++$stats[$result['stock']===1?'available':'sold'];
        }
        $meter?->pulse(true);
        self::runCarts($due,$width,$batch,$stats,$admit,$last);
        $batch?->complete();
        return $stats+['busy'=>false];
    }
}
