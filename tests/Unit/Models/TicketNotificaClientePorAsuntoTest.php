<?php

namespace Tests\Unit\Models;

use App\Models\Ticket;
use App\Models\TicketAsunto;
use Tests\TestCase;

class TicketNotificaClientePorAsuntoTest extends TestCase
{
    public function test_sin_asunto_sigue_avisando(): void
    {
        $ticket = new Ticket;

        $this->assertTrue($ticket->notificaClientePorAsunto());
    }

    public function test_respeta_el_flag_del_asunto_ya_cargado(): void
    {
        $ticket = new Ticket(['ticket_asunto_id' => 7]);

        $apagado = new TicketAsunto(['notificar_cliente' => false]);
        $ticket->setRelation('ticketAsunto', $apagado);
        $this->assertFalse($ticket->notificaClientePorAsunto());

        $prendido = new TicketAsunto(['notificar_cliente' => true]);
        $ticket->setRelation('ticketAsunto', $prendido);
        $this->assertTrue($ticket->notificaClientePorAsunto());
    }
}
