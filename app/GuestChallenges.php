<?php
declare(strict_types=1);
namespace App;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Claim once, never re-send after an ambiguous network result. No plaintext in the outbox. */
final class GuestChallenges
{
    public static function tick(int $limit=5):array
    {
        $stats=['sent'=>0,'failed'=>0,'uncertain'=>0];
        if(PHP_SAPI!=='cli'||!Alerts::readySince()||!GuestDelivery::production())return $stats+['disabled'=>true];
        // Expired challenges are purged in bounded slices by the inventory worker.
        $due=DB::table('guest_challenges')->where(['preview'=>0,'dispatch'=>'waiting'])
            ->where('expires_at','>',now()->addMinute())->orderBy('issued_at')->limit(max(1,min(10,$limit)))->pluck('challenge');
        foreach($due as $key){
            $job=DB::transaction(static function()use($key){
                $s=GuestSubscriptions::effective(true);
                $q=DB::table('guest_challenges')->where(['challenge'=>$key,'preview'=>0,'dispatch'=>'waiting']);
                $row=(clone $q)->lockForUpdate()->first();
                if(!$row)return null;
                $o=json_decode($row->options,true);
                if(!$s['enabled']||$s['revision']!==(int)$row->revision||!is_array($o)
                    ||!in_array($o['channel']??null,$s['channels'],true)
                    ||strtotime($row->expires_at)<=time()+60
                    ||!GuestSubscriptions::currentOffer($o)){
                    $q->delete();
                    return null;
                }
                $q->update(['dispatch'=>'sending','code_cipher'=>null]);
                return [$row,$o];
            },3);
            if(!$job)continue;
            [$row,$o]=$job;
            $status='failed';
            try{
                $target=Crypt::decryptString($o['target_cipher']);
                $code=Crypt::decryptString($row->code_cipher);
                $ref=hash_hmac('sha256',"guest-channel\0".$o['channel']."\0".$target,config('app.key'));
                if(hash_equals($row->target_ref,$ref)&&hash_equals($row->proof,hash_hmac('sha256',$key.':'.$code,config('app.key')))){
                    $tracking=1+hexdec(substr($key,0,7));
                    [$raw]=Delivery::guestSend($o['channel'],$target,$code,$tracking);
                    if(in_array($raw,['sent','uncertain'],true))$status=$raw;
                }
            }catch(\Throwable){
                $status='uncertain';
            }finally{
                unset($target,$code);
            }
            DB::table('guest_challenges')->where(['challenge'=>$key,'preview'=>0,'dispatch'=>'sending'])
                ->update(['dispatch'=>$status]);
            ++$stats[$status];
        }
        return $stats;
    }
}
