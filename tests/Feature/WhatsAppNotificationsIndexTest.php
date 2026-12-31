<?php

use App\Models\Gimnasio;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipNotification;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function reminderLogAdmin(): User
{
    $gym = Gimnasio::factory()->create();
    $user = User::factory()->create();
    $user->gimnasio_id = $gym->id;
    $user->save();
    Sanctum::actingAs($user);

    return $user;
}

function reminderLogEntry(int $gymId, array $memberAttrs = [], array $attrs = []): MembershipNotification
{
    $member = Member::factory()->create(array_merge([
        'gimnasio_id' => $gymId,
        'identification' => (string) fake()->unique()->numberBetween(10000000, 99999999),
        'phone' => '3001234567',
    ], $memberAttrs));
    $plan = MembershipPlan::factory()->create(['gym_id' => $gymId]);
    $membership = Membership::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

    $notification = MembershipNotification::create(array_merge([
        'gimnasio_id' => $gymId,
        'member_id' => $member->id,
        'membership_id' => $membership->id,
        'channel' => 'whatsapp',
        'type' => 'membership_expiring_soon',
        'status' => 'sent',
        'sent_at' => now(),
    ], $attrs));

    if (isset($attrs['created_at'])) {
        $notification->forceFill(['created_at' => $attrs['created_at']])->save();
    }

    return $notification;
}

test('lista solo los recordatorios del gimnasio con datos del cliente y resumen', function () {
    $user = reminderLogAdmin();
    reminderLogEntry($user->gimnasio_id, ['name' => 'Ana Pérez']);
    reminderLogEntry($user->gimnasio_id, ['name' => 'Luis'], ['status' => 'failed', 'sent_at' => null, 'error_message' => 'Número inválido']);
    reminderLogEntry(Gimnasio::factory()->create()->id, ['name' => 'Ajeno']);

    $response = $this->getJson('/api/whatsapp-notifications')->assertOk();

    $response->assertJsonCount(2, 'data')
        ->assertJsonPath('total', 2)
        ->assertJsonPath('summary.sent', 1)
        ->assertJsonPath('summary.failed', 1)
        ->assertJsonPath('summary.pending', 0);

    expect(collect($response->json('data'))->pluck('member.name')->all())->toEqualCanonicalizing(['Ana Pérez', 'Luis'])
        ->and($response->json('data.0.member.phone'))->toBe('3001234567')
        ->and($response->json('data.0.member'))->not->toHaveKey('fingerprint_data');
});

test('filtra por estado, tipo, fechas y búsqueda; el resumen ignora el filtro de estado', function () {
    $user = reminderLogAdmin();
    $gym = $user->gimnasio_id;
    reminderLogEntry($gym, ['name' => 'Ana', 'identification' => '111111'], ['created_at' => now()->subDays(10)]);
    reminderLogEntry($gym, ['name' => 'Beto'], ['status' => 'failed', 'sent_at' => null]);
    reminderLogEntry($gym, ['name' => 'Carla'], ['type' => 'membership_expires_today']);

    $this->getJson('/api/whatsapp-notifications?status=failed')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.member.name', 'Beto')
        ->assertJsonPath('summary.sent', 2)
        ->assertJsonPath('summary.failed', 1);

    $this->getJson('/api/whatsapp-notifications?type=membership_expires_today')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.member.name', 'Carla');

    $this->getJson('/api/whatsapp-notifications?from=' . now()->subDays(2)->toDateString() . '&to=' . now()->toDateString())
        ->assertOk()->assertJsonCount(2, 'data');

    $this->getJson('/api/whatsapp-notifications?search=111111')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.member.name', 'Ana');
});

test('rechaza filtros inválidos', function () {
    reminderLogAdmin();

    $this->getJson('/api/whatsapp-notifications?status=otro')->assertStatus(422)->assertJsonValidationErrors('status');
    $this->getJson('/api/whatsapp-notifications?from=2026-12-10&to=2026-12-01')->assertStatus(422)->assertJsonValidationErrors('to');
});
