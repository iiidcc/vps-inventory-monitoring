<?php
namespace App;
class Guard
{
    public function handle($r,\Closure $next)
    {
        if(config('app.preview',true)){
            abort_unless($r->ip()==='127.0.0.1',403);
        }
        $res=$next($r);
        $res->headers->set('X-Content-Type-Options','nosniff');
        $res->headers->set('X-Frame-Options','DENY');
        $res->headers->set('Referrer-Policy','no-referrer');
        $res->headers->set('Cache-Control','no-store, private');
        if(!$res->headers->has('Content-Security-Policy'))$res->headers->set('Content-Security-Policy',"default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; img-src 'self' data:; font-src 'self' data:; style-src 'self' 'unsafe-inline'; form-action 'self'");
        if(config('app.preview')||!($r->is('/')||$r->is('vendor/*')))$res->headers->set('X-Robots-Tag','noindex, nofollow');
        return $res;
    }
}
