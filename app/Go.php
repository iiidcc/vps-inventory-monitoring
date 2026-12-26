<?php
namespace App;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use DateTimeImmutable;
use DateTimeZone;

final class Go{
    private static function resolve(string $key):array {
        $s=Portal::settings();
        if($key==='coupon'){
            abort_unless($s['show_coupon']&&$s['coupon']!=='',404);
            foreach(['campaign_start','campaign_end'] as $k){
                $val=str_replace('T',' ',trim($s[$k]));
                if($val==='')continue;
                $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$val,new DateTimeZone('Asia/Shanghai'));
                abort_unless($date&&$date->format('Y-m-d H:i')===$val&&($k==='campaign_start'?time()>=$date->getTimestamp():time()<$date->getTimestamp()),410);
            }
            $destination=$s['coupon_url']; $title='优惠活动 · '.$s['coupon']; $shop='商家优惠页';
        }else{
            abort_unless(preg_match('/^[1-9]\d{0,17}$/D',$key),404);
            $p=DB::table('products as p')->join('vendors as v','v.id','=','p.vendor_id')
              ->where(['p.id'=>(int)$key,'p.enabled'=>1,'p.visible'=>1,'v.enabled'=>1,'v.visible'=>1])
              ->whereNull('p.deleted_at')->first(['p.name','p.buy','v.name as merchant']);
            abort_unless($p,404);
            $title=trim(html_entity_decode(strip_tags($p->name),ENT_QUOTES | ENT_HTML5,'UTF-8'));
            $destination=$p->buy;$shop=$p->merchant;
        }
        abort_unless(Portal::link($destination)&&!preg_match('/[\r\n]/',$destination),404);
        $host=strtolower(parse_url($destination,PHP_URL_HOST));
        abort_unless($host!==strtolower(parse_url(config('app.url'),PHP_URL_HOST))&&str_contains($host,'.'),422);
        return compact('title','shop','destination','host','s');
    }
    public function page(string $key){
        $info=self::resolve($key);
        $info['next']=URL::temporarySignedRoute('stock.out',now()->addMinutes(10),[
           'key'=>$key,'rev'=>hash('sha256',$info['destination'])
        ],false);
        unset($info['destination']);
        return response()->view('go',$info);
    }
    public function out(Request $r,string $key){
        $info=self::resolve($key);
        abort_unless($r->query('rev')===hash('sha256',$info['destination']),410);
        if(!config('app.preview')&&!$r->isMethod('HEAD')&&$key!=='coupon'){
            DB::transaction(function()use($key){
                DB::statement('INSERT INTO clicks(product_id,hits) VALUES (?,1) ON DUPLICATE KEY UPDATE hits=hits+1',[(int)$key]);
                DB::statement('INSERT INTO click_days(day,product_id,hits) VALUES (?,?,1) ON DUPLICATE KEY UPDATE hits=hits+1',[date('Y-m-d'),(int)$key]);
            });
        }
        return redirect()->away($info['destination']);
    }
}
