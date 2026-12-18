<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\PowerSchoolOpenIdLoginController;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Pear\OpenId\OpenId;
use Tests\TestCase;

class PowerSchoolOpenIdLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    private function callbackUrl(): string
    {
        return '/auth/powerschool/openid/verify?'.http_build_query([
            'openid.mode' => 'id_res',
            'openid.ns' => OpenId::NS_2_0,
            'openid.identity' => 'https://school.example.org/openid/staff/42',
            'openid.claimed_id' => 'https://school.example.org/openid/staff/42',
            'openid.ext1.value.usertype' => 'staff',
            'openid.ext1.value.usersDCID' => '42',
            'openid.ext1.value.email' => 'staff@example.test',
            'openid.ext1.value.schoolID' => $this->school->school_number,
            'openid.ext1.value.adminSchools' => json_encode([$this->school->school_number]),
        ]);
    }

    public function test_verified_staff_sign_in_is_scoped_to_the_current_tenant_and_school(): void
    {
        $other = Tenant::factory()->testing()->create(['domain' => 'other.example.test']);
        $foreign = $other->users()->save(User::factory()->make(['sis_id' => 42]));
        $before = $foreign->fresh()->getAttributes();

        // Simulate the provider decision only. Keep the route, guard and user factory real.
        $this->partialMock(PowerSchoolOpenIdLoginController::class)
            ->shouldAllowMockingProtectedMethods()
            ->shouldReceive('verifyOpenIdAssertion')->once()->andReturn(true);

        $this->get($this->callbackUrl())->assertRedirect('/home');

        $local = User::where('sis_id', 42)->sole();
        $this->assertAuthenticatedAs($local);
        $this->assertSame($this->tenant->id, $local->tenant_id);
        $this->assertSame($this->school->id, $local->school_id);
        $this->assertTrue($local->isA('staff'));
        $this->assertSame($before, $foreign->fresh()->getAttributes());
    }

    public function test_rejected_assertion_cannot_update_or_sign_in_an_existing_user(): void
    {
        $user = $this->createUser(['sis_id' => 42]);
        $before = $user->fresh()->getAttributes();
        $this->partialMock(PowerSchoolOpenIdLoginController::class)
            ->shouldAllowMockingProtectedMethods()
            ->shouldReceive('verifyOpenIdAssertion')->once()->andReturn(false);

        $this->get($this->callbackUrl())->assertForbidden();

        $this->assertGuest();
        $this->assertSame($before, $user->fresh()->getAttributes());
    }

    public function test_another_tenants_session_cannot_reach_the_verifier(): void
    {
        $other = Tenant::factory()->testing()->create(['domain' => 'other.example.test']);
        $this->partialMock(PowerSchoolOpenIdLoginController::class)
            ->shouldAllowMockingProtectedMethods()
            ->shouldNotReceive('verifyOpenIdAssertion');

        $this->withSession(['ensure_valid_tenant_session_tenant_id' => $other->id])
            ->get($this->callbackUrl())->assertUnauthorized();

        $this->assertGuest();
    }
}
