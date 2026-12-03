<?php

namespace App\Providers;

use App\Services\PaperTrading\PaperTradingLogService;
use App\Services\Prediction\FeatureBuilderService;
use App\Services\Prediction\ResearchPredictionFeatureService;
use App\Services\Prediction\ResearchRankingService;
use App\Services\System\SchedulerProbe;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Layanan yang menampilkan prediksi memakai salinan harga segar; ekspor data latih tetap memakai data/stocks.
        $this->app->when([FeatureBuilderService::class, ResearchRankingService::class, PaperTradingLogService::class])
            ->needs(ResearchPredictionFeatureService::class)
            ->give(fn () => ResearchPredictionFeatureService::forServing());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Heartbeat scheduler: tiap `schedule:run` (dipanggil LaunchAgent tiap 60 detik) dicatat
        // ke cache, dipakai /health untuk tahu scheduler masih hidup. Lihat SchedulerProbe.
        Event::listen(CommandStarting::class, function (CommandStarting $event) {
            if ($event->command === 'schedule:run') {
                $this->app->make(SchedulerProbe::class)->recordHeartbeat();
            }
        });
    }
}
