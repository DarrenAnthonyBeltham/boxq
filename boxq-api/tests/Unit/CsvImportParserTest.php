<?php

namespace Tests\Unit;

use App\Events\NotificationCreated;
use App\Models\Notification;
use App\Services\CsvImportParser;
use Tests\TestCase;

class CsvImportParserTest extends TestCase
{
    public function test_parses_valid_and_invalid_vendor_csv_rows(): void
    {
        $parser = new CsvImportParser;
        $csv = "name,email,tax_id,payment_terms,address\n"
            ."Acme Co,billing@acme.com,01.234.567.8-901.000,Net 30,Jakarta\n"
            ."Bad Vendor,not-an-email,,Net 15,Bandung\n";

        $result = $parser->parseVendors($csv);

        $this->assertCount(1, $result['valid']);
        $this->assertSame('billing@acme.com', $result['valid'][0]['email']);
        $this->assertCount(1, $result['errors']);
        $this->assertSame(3, $result['errors'][0]['row']);
    }

    public function test_parses_valid_and_invalid_product_csv_rows(): void
    {
        $parser = new CsvImportParser;
        $csv = "name,sku,category,price,description\n"
            ."USB-C Dock,dock-01,Hardware,89.5,Thunderbolt dock\n"
            ."Broken Item,,Hardware,-10,Invalid\n";

        $result = $parser->parseProducts($csv);

        $this->assertCount(1, $result['valid']);
        $this->assertSame('DOCK-01', $result['valid'][0]['sku']);
        $this->assertSame(89.5, $result['valid'][0]['price']);
        $this->assertCount(1, $result['errors']);
    }

    public function test_notification_created_event_targets_string_user_private_channel(): void
    {
        $notif = new Notification([
            'user_id' => '65f1a2b3c4d5e6f7a8b9c0d1',
            'title' => 'Approved',
            'message' => 'Your request was approved',
            'type' => 'success',
            'link' => '/requisition/123',
            'is_read' => false,
        ]);

        $event = new NotificationCreated($notif);
        $channels = $event->broadcastOn();

        $this->assertSame('private-App.Models.User.65f1a2b3c4d5e6f7a8b9c0d1', $channels[0]->name);
        $this->assertSame('notification.created', $event->broadcastAs());
        $this->assertSame('Approved', $event->broadcastWith()['title']);
    }
}
