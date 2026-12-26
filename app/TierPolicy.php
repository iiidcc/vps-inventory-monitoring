<?php
declare(strict_types=1);
namespace App;

use InvalidArgumentException;

final class TierPolicy
{
    public const DEFAULTS = [
        'tier_enabled'=>1, 'tier_hot_min'=>2, 'tier_sub_min'=>5,
        'tier_sold_min'=>10, 'tier_available_min'=>30,
        'tier_discovery_min'=>1440, 'tier_sync_min'=>1440,
    ];

    public static function value(string $key, mixed $val): int
    {
        if (!isset(self::DEFAULTS[$key])) throw new InvalidArgumentException('未知的分级设置');
        [$lo,$hi] = match ($key) {
            'tier_enabled'=>[0,1],
            'tier_discovery_min','tier_sync_min'=>[60,10080],
            default=>[1,1440],
        };
        if ((!is_string($val) && !is_int($val)) || !preg_match('/^(0|[1-9][0-9]{0,4})$/D',(string)$val)
            || (int)$val < $lo || (int)$val > $hi) {
            throw new InvalidArgumentException("请填写 $lo 至 $hi 之间的整数");
        }
        return (int)$val;
    }

    public static function plan(array $cfg,int $vendorSeconds,?int $stock,bool $hot,bool $sub,int $failures=0):array
    {
        $cfg+=self::DEFAULTS;
        if (!$cfg['tier_enabled']) {
            [$label,$sec]=['商家间隔',max(60,$vendorSeconds)];
        } else {
            [$label,$key]=match(true){
                $stock===1 && !$failures=>['有货','tier_available_min'],
                $stock===0 && $hot=>['热门缺货','tier_hot_min'],
                $stock===0 && $sub=>['订阅缺货','tier_sub_min'],
                $stock===0=>['普通缺货','tier_sold_min'],
                default=>['待核实','tier_sold_min'],
            };
            $sec=60*self::value($key,$cfg[$key]);
        }
        $backoff=min(3600,$sec*((1<<min(5,max(0,$failures)))-1));
        return [$label,$sec+$backoff];
    }

    /** Re-evaluate from last check so a subscription, hot flag or frequency change takes effect next tick. */
    public static function timing(object $row,array $cfg,int $vendorSeconds,bool $sub):array
    {
        [$label,$secs]=self::plan($cfg,$vendorSeconds,isset($row->stock)?(int)$row->stock:null,
            !empty($row->hot),$sub,(int)($row->failures??0));
        $at=!empty($row->checked_at)&&!empty($row->next_at)?strtotime($row->checked_at)+$secs:0;
        return [$label,$secs,$at];
    }

    /** Catalogue evidence may corroborate, never create, flip or repair a stock value. */
    public static function assess(object $p,?int $hint,?string $lastCart,int $now):string
    {
        if ($hint===null) return 'missing';
        if (!isset($p->stock) || !empty($p->failures) || empty($p->last_success_at)) return 'unconfirmed';
        if ((int)$p->stock!==$hint) return 'changed';
        $at=$lastCart?strtotime($lastCart):false;
        return $at && $at<=$now && $at>$now-86400 ? 'same' : 'recheck';
    }
}

