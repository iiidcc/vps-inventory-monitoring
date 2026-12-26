<?php
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Console\Scheduling\Schedule;

return Application::configure(basePath:dirname(__DIR__))
    ->withRouting(web:__DIR__.'/../routes/web.php',commands:__DIR__.'/../routes/console.php')
    ->withMiddleware(function(Middleware $m){
        $m->web(append:[\App\Guard::class]);
        $m->validateCsrfTokens(except:[]);
    })->withExceptions(function(Exceptions $e){
        $e->shouldRenderJsonWhen(fn(Request $req,$ex)=>$req->is('api/*')||$req->expectsJson());
    })->withSchedule(function(Schedule $schedule){
        $schedule->command('stock:tick')->everyMinute()->withoutOverlapping(30);
        $schedule->command('stock:deliver')->everyMinute()->withoutOverlapping(15);
        $schedule->command('stock:prune')->dailyAt('03:38')->withoutOverlapping(60);
        $schedule->command('stock:discover')->hourlyAt(19)->withoutOverlapping(90);
    })->create();
