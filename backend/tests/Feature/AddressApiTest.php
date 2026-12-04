<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\User;
use App\Modules\Address\Services\AddressService;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AddressApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_guest_cannot_access_address_endpoints(): void
    {
        $this->getJson('/api/v1/addresses')->assertUnauthorized();
        $this->postJson('/api/v1/addresses', $this->addressPayload())->assertUnauthorized();
        $this->getJson('/api/v1/addresses/1')->assertUnauthorized();
        $this->putJson('/api/v1/addresses/1', ['label' => 'Office'])->assertUnauthorized();
        $this->patchJson('/api/v1/addresses/1', ['label' => 'Office'])->assertUnauthorized();
        $this->deleteJson('/api/v1/addresses/1')->assertUnauthorized();
        $this->patchJson('/api/v1/addresses/1/default')->assertUnauthorized();
    }

    public function test_users_can_only_list_and_view_their_own_addresses(): void
    {
        $owner = $this->createUser();
        $otherUser = $this->createUser('other@example.test');
        $ownedAddress = $this->createAddress($owner);
        $otherAddress = $this->createAddress($otherUser);

        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/addresses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownedAddress->id)
            ->assertJsonPath('data.0.is_default', true);
        $this->getJson("/api/v1/addresses/{$ownedAddress->id}")
            ->assertOk()
            ->assertJsonPath('data.recipient_name', 'Test Recipient');
        $this->getJson("/api/v1/addresses/{$otherAddress->id}")->assertNotFound();
    }

    public function test_first_address_is_default_and_additional_address_does_not_replace_it(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user);

        $firstResponse = $this->postJson('/api/v1/addresses', $this->addressPayload([
            'label' => 'Rumah',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.is_default', true);
        $firstId = $firstResponse->json('data.id');

        $secondResponse = $this->postJson('/api/v1/addresses', $this->addressPayload([
            'label' => 'Kantor',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.is_default', false);
        $secondId = $secondResponse->json('data.id');

        $this->assertSame(
            1,
            Address::query()->where('user_id', $user->id)->where('is_default', true)->count()
        );
        $this->assertTrue(Address::findOrFail($firstId)->is_default);
        $this->assertFalse(Address::findOrFail($secondId)->is_default);
    }

    public function test_user_can_update_their_address_with_put_or_patch(): void
    {
        $user = $this->createUser();
        $address = $this->createAddress($user);
        Sanctum::actingAs($user);

        $this->patchJson("/api/v1/addresses/{$address->id}", [
            'recipient_name' => 'Updated Recipient',
            'notes' => 'Near the main gate',
        ])
            ->assertOk()
            ->assertJsonPath('data.recipient_name', 'Updated Recipient')
            ->assertJsonPath('data.notes', 'Near the main gate');

        $this->putJson("/api/v1/addresses/{$address->id}", [
            'label' => 'Kantor',
            'postal_code' => '12345',
        ])
            ->assertOk()
            ->assertJsonPath('data.label', 'Kantor')
            ->assertJsonPath('data.postal_code', '12345')
            ->assertJsonPath('data.is_default', true);
    }

    public function test_deleting_non_default_address_keeps_default_and_deleting_default_promotes_oldest_remaining(): void
    {
        $user = $this->createUser();
        $firstAddress = $this->createAddress($user, ['label' => 'Rumah']);
        $secondAddress = $this->createAddress($user, ['label' => 'Kantor']);
        $thirdAddress = $this->createAddress($user, ['label' => 'Lainnya']);
        Sanctum::actingAs($user);

        $this->deleteJson("/api/v1/addresses/{$secondAddress->id}")
            ->assertOk()
            ->assertJsonPath('data', null);
        $this->assertTrue($firstAddress->fresh()->is_default);

        $this->deleteJson("/api/v1/addresses/{$firstAddress->id}")->assertOk();
        $this->assertTrue($thirdAddress->fresh()->is_default);
        $this->assertSame(
            1,
            Address::query()->where('user_id', $user->id)->where('is_default', true)->count()
        );

        $this->deleteJson("/api/v1/addresses/{$thirdAddress->id}")->assertOk();
        $this->assertSame(0, Address::query()->where('user_id', $user->id)->count());
    }

    public function test_user_can_change_default_and_only_one_default_remains(): void
    {
        $user = $this->createUser();
        $firstAddress = $this->createAddress($user);
        $secondAddress = $this->createAddress($user, ['label' => 'Kantor']);
        Sanctum::actingAs($user);

        $this->patchJson("/api/v1/addresses/{$secondAddress->id}/default")
            ->assertOk()
            ->assertJsonPath('data.id', $secondAddress->id)
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse($firstAddress->fresh()->is_default);
        $this->assertSame(
            1,
            Address::query()->where('user_id', $user->id)->where('is_default', true)->count()
        );
    }

    public function test_clearing_default_flag_promotes_another_address_or_keeps_the_only_default(): void
    {
        $user = $this->createUser();
        $firstAddress = $this->createAddress($user);
        $secondAddress = $this->createAddress($user, ['label' => 'Kantor']);
        Sanctum::actingAs($user);

        $this->patchJson("/api/v1/addresses/{$firstAddress->id}", [
            'is_default' => false,
        ])->assertOk();
        $this->assertTrue($secondAddress->fresh()->is_default);
        $this->assertFalse($firstAddress->fresh()->is_default);

        $this->deleteJson("/api/v1/addresses/{$secondAddress->id}")->assertOk();
        $this->patchJson("/api/v1/addresses/{$firstAddress->id}", [
            'is_default' => false,
        ])->assertOk()->assertJsonPath('data.is_default', true);
    }

    public function test_user_cannot_update_delete_or_set_another_users_address_as_default(): void
    {
        $owner = $this->createUser();
        $intruder = $this->createUser('intruder@example.test');
        $address = $this->createAddress($owner);
        Sanctum::actingAs($intruder);

        $this->patchJson("/api/v1/addresses/{$address->id}", [
            'recipient_name' => 'Modified by intruder',
        ])->assertNotFound();
        $this->deleteJson("/api/v1/addresses/{$address->id}")->assertNotFound();
        $this->patchJson("/api/v1/addresses/{$address->id}/default")->assertNotFound();

        $this->assertSame('Test Recipient', $address->fresh()->recipient_name);
        $this->assertTrue($address->fresh()->is_default);
    }

    public function test_invalid_address_fields_are_rejected_without_persisting_changes(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/addresses', $this->addressPayload([
            'phone' => 'not-a-phone',
            'postal_code' => '1234',
            'village' => '',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'postal_code', 'village']);
        $this->assertDatabaseCount('addresses', 0);

        $address = $this->createAddress($user);
        $this->patchJson("/api/v1/addresses/{$address->id}", [
            'postal_code' => 'ABCDE',
            'is_default' => 'not-a-boolean',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['postal_code', 'is_default']);
        $this->assertSame('12345', $address->fresh()->postal_code);
        $this->assertTrue($address->fresh()->is_default);
    }

    public function test_database_constraint_prevents_multiple_default_addresses_for_one_user(): void
    {
        $user = $this->createUser();
        $firstAddress = $this->createAddress($user);

        $this->expectException(QueryException::class);
        $this->createAddress($user, ['label' => 'Kantor', 'is_default' => true]);
        $this->assertTrue($firstAddress->fresh()->is_default);
    }

    public function test_failed_default_address_creation_rolls_back_previous_default_change(): void
    {
        $user = $this->createUser();
        $firstAddress = $this->createAddress($user);

        try {
            app(AddressService::class)->createForUser($user->id, $this->addressPayload([
                'label' => null,
                'is_default' => true,
            ]));
            $this->fail('Expected address creation to fail.');
        } catch (QueryException) {
            $this->assertTrue($firstAddress->fresh()->is_default);
            $this->assertSame(
                1,
                Address::query()->where('user_id', $user->id)->where('is_default', true)->count()
            );
        }
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('addresses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('recipient_name', 150);
            $table->string('phone', 30);
            $table->string('label', 50);
            $table->string('province', 100);
            $table->string('city', 100);
            $table->string('district', 100);
            $table->string('village', 100);
            $table->string('postal_code', 5);
            $table->text('address_detail');
            $table->text('notes')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        DB::statement('
            CREATE UNIQUE INDEX addresses_one_default_per_user
            ON addresses (user_id)
            WHERE is_default = true
        ');
    }

    private function createUser(string $email = 'customer@example.test'): User
    {
        return User::create([
            'name' => 'Test Customer',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function createAddress(User $user, array $overrides = []): Address
    {
        return $user->addresses()->create(array_merge(
            $this->addressPayload(),
            ['is_default' => ! $user->addresses()->exists()],
            $overrides
        ));
    }

    private function addressPayload(array $overrides = []): array
    {
        return array_merge([
            'recipient_name' => 'Test Recipient',
            'phone' => '+6281234567890',
            'label' => 'Rumah',
            'province' => 'DKI Jakarta',
            'city' => 'Jakarta Selatan',
            'district' => 'Kebayoran Baru',
            'village' => 'Melawai',
            'postal_code' => '12345',
            'address_detail' => 'Jl. Contoh No. 1',
            'notes' => null,
        ], $overrides);
    }
}
