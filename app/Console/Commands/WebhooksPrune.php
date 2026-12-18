<?php

namespace App\Console\Commands;

use App\Enums\DeliveryStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class WebhooksPrune extends Command
{
    protected $signature = 'contexico:webhooks-prune {--chunk=500}';

    protected $description = 'Delete finished webhook deliveries and events older than MODULES_WEBHOOK_RETENTION_DAYS (in batches; scheduled daily)';

    public function handle(): int
    {
        $before = Carbon::now()->subDays((int) config('contexico.modules.webhook_retention_days'));
        $chunk = max(1, (int) $this->option('chunk'));
        $deliveries = 0;

        do {
            $ids = WebhookDelivery::query()->where('status', '!=', DeliveryStatus::Pending->value)->where('updated_at', '<', $before)->limit($chunk)->pluck('id');
            $deliveries += WebhookDelivery::query()->whereIn('id', $ids)->delete();
        } while ($ids->count() === $chunk);

        $events = 0;
        do {
            $ids = WebhookEvent::query()->where('occurred_at', '<', $before)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('webhook_deliveries as d')->whereColumn('d.webhook_event_id', 'webhook_events.id'))->limit($chunk)->pluck('id');
            $events += WebhookEvent::query()->whereIn('id', $ids)->delete();
        } while ($ids->count() === $chunk);

        $this->line("Pruned deliveries: $deliveries, events: $events.");

        return self::SUCCESS;
    }
}
