<?php

use App\Jobs\DeliverMail;
use App\Models\Admin;
use App\Models\Invoice;
use App\Models\User;
use App\Notifications\BusinessMailNotification;
use App\Services\AuditLogService;
use App\Services\MailDeliveryService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

function deliveryTestInvoice(string $email = 'customer@example.test'): Invoice
{
    return Invoice::create([
        'number' => 'INV-DELIVERY',
        'customer_name' => 'Customer',
        'customer_email' => $email,
        'description' => 'Services',
        'amount_minor' => 10000,
        'currency' => 'USD',
        'issued_on' => today(),
        'due_on' => today()->addWeek(),
    ]);
}

it('queues one scoped delivery and cancels stale customer data before sending', function () {
    Queue::fake();
    Notification::fake();
    $user = User::factory()->create();
    $invoice = deliveryTestInvoice($user->email);
    $mail = new BusinessMailNotification($invoice->number, 'Review the current invoice');
    $service = app(MailDeliveryService::class);
    $delivery = $service->queue($invoice, $user, $mail, 'invoice.reminder', deduplicationKey: 'today');
    $same = $service->queue($invoice, $user, $mail, 'invoice.reminder', deduplicationKey: 'today');
    expect($same->id)->toBe($delivery->id);
    Queue::assertPushed(DeliverMail::class, 1);
    expect(DB::table('mail_deliveries')->value('email'))->not->toBe($user->email);
    $invoice->update(['customer_email' => 'changed@example.test']);
    (new DeliverMail($delivery->id))->handle(app(AuditLogService::class));
    expect($delivery->refresh()->status)->toBe('cancelled');
    Notification::assertNothingSent();
});

it('delivers once and records transport acceptance rather than claiming inbox receipt', function () {
    Queue::fake();
    Notification::fake();
    $user = User::factory()->create();
    $invoice = deliveryTestInvoice($user->email);
    $mail = new BusinessMailNotification($invoice->number, 'Receipt');
    $delivery = app(MailDeliveryService::class)->queue($invoice, $user, $mail, 'invoice.receipt_sent');
    $job = new DeliverMail($delivery->id);
    $job->handle(app(AuditLogService::class));
    $job->handle(app(AuditLogService::class));
    Notification::assertSentToTimes($user, BusinessMailNotification::class, 1);
    expect($delivery->refresh()->status)->toBe('sent')->and($delivery->attempts)->toBe(1);
    $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.receipt_sent', 'subject_id' => $invoice->id]);
});

it('does not dispatch delivery after a business transaction rolls back', function () {
    Queue::fake();
    $invoice = deliveryTestInvoice();
    try {
        DB::transaction(function () use ($invoice): void {
            app(MailDeliveryService::class)->queue($invoice, $invoice->customer_email, new BusinessMailNotification($invoice->number, 'Pending'), 'invoice.reminder');
            throw new RuntimeException('Rollback');
        });
    } catch (RuntimeException) {
    }
    $this->assertDatabaseCount('mail_deliveries', 0);
    Queue::assertNothingPushed();
});

it('stores encrypted job payloads and redacts provider failures while permitting retry', function () {
    $user = User::factory()->create();
    $invoice = deliveryTestInvoice($user->email);
    config(['queue.default' => 'database']);
    $mail = new BusinessMailNotification($invoice->number, 'qa-sensitive-message');
    $delivery = app(MailDeliveryService::class)->queue($invoice, $user, $mail, 'invoice.receipt_sent');
    $payload = DB::table('jobs')->value('payload');
    expect($payload)->not->toContain('qa-sensitive-message');
    Notification::shouldReceive('sendNow')->once()->andThrow(new RuntimeException('qa-private-provider-detail'));
    $job = new DeliverMail($delivery->id);
    expect(fn () => $job->handle(app(AuditLogService::class)))->toThrow(RuntimeException::class, 'Email delivery failed; retry is scheduled.');
    expect($delivery->refresh()->status)->toBe('retrying')->and($delivery->error_code)->toBe('mail_transport_failed');
    $job->failed(new RuntimeException('qa-private-provider-detail'));
    expect($delivery->refresh()->status)->toBe('failed');
    $this->assertDatabaseMissing('audit_logs', ['description' => 'qa-private-provider-detail']);
});

it('recovers committed mail after dispatch failure without exposing its message', function () {
    Queue::fake();
    Notification::fake();
    $invoice = deliveryTestInvoice();
    $delivery = app(MailDeliveryService::class)->queue($invoice, $invoice->customer_email, new BusinessMailNotification($invoice->number, 'private recovery message'), 'invoice.receipt_sent');
    expect(DB::table('mail_deliveries')->where('id', $delivery->id)->value('notification'))->not->toContain('private recovery message');
    $delivery->update(['status' => 'pending', 'error_code' => 'queue_dispatch_failed', 'updated_at' => now()->subMinutes(3)]);
    $this->artisan('mail:recover-pending')->assertSuccessful();
    expect($delivery->fresh()->status)->toBe('queued');
    (new DeliverMail($delivery->id))->handle(app(AuditLogService::class));
    expect($delivery->fresh()->status)->toBe('sent');
});

it('cancels queued mail when the administrator loses access', function (string $change) {
    $this->seed(RoleAndPermissionSeeder::class);
    Queue::fake();
    Notification::fake();
    $admin = Admin::factory()->create(['is_active' => true]);
    $admin->givePermissionTo('invoices.view');
    $invoice = deliveryTestInvoice();
    $delivery = app(MailDeliveryService::class)->queue($invoice, $admin, new BusinessMailNotification($invoice->number, 'Update'), 'invoice.creator_notified', 'invoices.view');
    match ($change) {
        'permission' => $admin->revokePermissionTo('invoices.view'),
        'email' => $admin->update(['email' => 'changed@example.test']),
        'inactive' => $admin->update(['is_active' => false]),
    };
    (new DeliverMail($delivery->id))->handle(app(AuditLogService::class));
    expect($delivery->fresh()->status)->toBe('cancelled');
    Notification::assertNothingSent();
})->with(['permission', 'email', 'inactive']);
