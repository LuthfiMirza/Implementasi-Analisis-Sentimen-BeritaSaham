<?php

namespace Tests\Feature;

use App\Services\System\SchedulerProbe;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_returns_json_structure_with_services_status(): void
    {
        $this->fakeApis();
        $this->fakeWorkerPid(null);
        app(SchedulerProbe::class)->recordHeartbeat();

        $response = $this->get('/health');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'status',
            'timestamp',
            'services' => [
                'database' => ['status', 'open_trades', 'closed_trades'],
                'sentiment_api' => ['status', 'port'],
                'prediction_api' => ['status', 'port'],
                'scheduler' => ['status'],
            ],
            'summary',
        ]);

        $json = $response->json();
        $this->assertSame('healthy', $json['status']);
        $this->assertSame('ok', $json['services']['database']['status']);
        $this->assertSame('ok', $json['services']['sentiment_api']['status']);
        $this->assertSame('ok', $json['services']['prediction_api']['status']);
        $this->assertSame('ok', $json['services']['scheduler']['status']);
        $this->assertSame('schedule:run', $json['services']['scheduler']['mode']);
    }

    public function test_health_endpoint_reports_degraded_when_scheduler_heartbeat_is_stale(): void
    {
        $this->fakeApis();
        $this->fakeWorkerPid(null);
        $this->travelTo(now()->subMinutes(10));
        app(SchedulerProbe::class)->recordHeartbeat();
        $this->travelBack();

        $response = $this->get('/health');

        $response->assertStatus(207);
        $response->assertJsonPath('status', 'degraded');
        $response->assertJsonPath('services.scheduler.status', 'inactive');
        $response->assertJsonPath('services.scheduler.mode', null);
    }

    public function test_health_endpoint_reports_degraded_when_scheduler_never_ran(): void
    {
        $this->fakeApis();
        $this->fakeWorkerPid(null);

        $this->get('/health')
            ->assertStatus(207)
            ->assertJsonPath('services.scheduler.status', 'inactive')
            ->assertJsonPath('services.scheduler.last_run_at', null);
    }

    public function test_schedule_work_process_counts_as_running_without_heartbeat(): void
    {
        $this->fakeApis();
        $this->fakeWorkerPid(12345);

        $this->get('/health')
            ->assertStatus(200)
            ->assertJsonPath('services.scheduler.mode', 'schedule:work')
            ->assertJsonPath('services.scheduler.pid', 12345);
    }

    public function test_only_schedule_run_command_records_heartbeat(): void
    {
        // CommandStarting cuma di-dispatch kalau artisan dijalankan dari CLI sungguhan
        // ($this->artisan() di test tidak memicunya), jadi event-nya dikirim manual.
        $probe = app(SchedulerProbe::class);
        $input = new ArrayInput([]);
        $output = new NullOutput;

        event(new CommandStarting('news:fetch', $input, $output));
        $this->assertNull($probe->lastRunAt());

        event(new CommandStarting('schedule:run', $input, $output));
        $this->assertNotNull($probe->lastRunAt());
    }

    private function fakeApis(): void
    {
        Http::fake([
            'http://127.0.0.1:8002/docs' => Http::response('<html>docs</html>', 200),
            'http://127.0.0.1:8001/docs' => Http::response('<html>docs</html>', 200),
        ]);
    }

    private function fakeWorkerPid(?int $pid): void
    {
        $this->app->instance(SchedulerProbe::class, new class($pid) extends SchedulerProbe
        {
            public function __construct(private ?int $fakePid) {}

            public function workerPid(): ?int
            {
                return $this->fakePid;
            }
        });
    }
}
