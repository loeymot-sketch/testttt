<?php

namespace Tests\Feature\Push;

use App\Events\OrderCreated;
use App\Jobs\SendFcmNotificationJob;
use App\Listeners\SendFcmOnOrderCreated;
use App\Models\Branch;
use App\Models\Order;
use App\Services\Orders\CustomerTicketCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/** [NUMÉRO CLIENT 2026-12-02] Le message « commande confirmée » au client en ligne porte son ticket ; la cuisine garde notre numéro. */
class NumeroClientNouvelleCommandeTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_client_en_ligne_lit_son_ticket_et_la_cuisine_notre_numero(): void
    {
        Bus::fake();
        $this->seedMinimalSettings();
        $o = Order::factory()->create(['branch_id' => Branch::factory()->create()->id, 'queue_number' => 'A0071', 'source_surface' => 'web']);

        (new SendFcmOnOrderCreated())->handle(new OrderCreated($o));

        $titres = [];
        Bus::assertDispatched(SendFcmNotificationJob::class, function (SendFcmNotificationJob $j) use (&$titres) {
            $titres[] = serialize($j);

            return true;
        });
        $tout = implode("\n", $titres);
        $this->assertStringContainsString('Commande #'.CustomerTicketCode::forOrder($o).' confirmée', $tout);
        $this->assertStringNotContainsString('Commande #A0071 confirmée', $tout);
        $this->assertStringContainsString('Nouvelle commande #A0071', $tout);
    }
}
