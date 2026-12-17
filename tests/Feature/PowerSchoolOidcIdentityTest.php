<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use GrantHolle\PowerSchool\Api\Facades\PowerSchool;
use GrantHolle\PowerSchool\Api\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PowerSchoolOidcIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->tenant->update([
            'allow_oidc_login' => true,
            'ps_url' => 'https://school.example.test',
            'ps_client_id' => 'synthetic-client',
            'ps_secret' => 'synthetic-secret',
        ]);
    }

    private function signInWithClaims(array $claims): TestResponse
    {
        $payload = json_encode(['nonce' => 'synthetic-nonce'] + $claims, JSON_THROW_ON_ERROR);
        Http::fake([
            'https://school.example.test/oauth2/.well-known/openid-configuration' => Http::response([
                'token_endpoint' => 'https://school.example.test/token',
            ]),
            'https://school.example.test/token' => Http::response([
                'id_token' => 'a.'.base64_encode($payload).'.c',
            ]),
        ]);

        return $this->withSession(['_token' => 'synthetic-state', 'ps_oidc_nonce' => 'synthetic-nonce'])
            ->get('/auth/powerschool/oidc?state=synthetic-state&code=synthetic-code');
    }

    public function test_missing_email_cannot_provision_a_user(): void
    {
        $this->assertRejected(['persona' => 'staff', 'ps_dcid' => 81234]);
    }

    public function test_disabled_tenant_never_contacts_powerschool(): void
    {
        $this->tenant->update(['allow_oidc_login' => false]);
        $this->signInWithClaims([
            'persona' => 'staff', 'ps_dcid' => 81234, 'email' => 'staff@example.test',
        ])->assertNotFound();

        Http::assertNothingSent();
        $this->assertGuest();
    }

    public function test_disabled_persona_stays_forbidden_with_valid_details(): void
    {
        config(['powerschool-auth.staff.allowed' => false]);
        $this->assertRejected(['persona' => 'staff', 'ps_dcid' => 81234, 'email' => 'staff@example.test']);
    }

    public static function invalidEmails(): array
    {
        return [
            'missing' => [[]],
            'null' => [['email' => null]],
            'blank' => [['email' => '   ']],
            'malformed' => [['email' => 'invalid']],
            'array' => [['email' => ['staff@example.test']]],
            'too long' => [['email' => str_repeat('a', 256).'@example.test']],
        ];
    }

    #[DataProvider('invalidEmails')]
    public function test_bad_email_cannot_modify_an_existing_account(array $claims): void
    {
        $user = $this->createUser(['guardian_id' => 81234]);
        $before = $user->fresh()->getAttributes();

        $this->assertRejected($claims + ['persona' => 'parent', 'dcid' => '81234', 'given_name' => 'Changed']);

        $this->assertSame($before, $user->fresh()->getAttributes());
    }

    public static function invalidIdentifiers(): array
    {
        return [
            'absent' => [[]],
            'null' => [['ps_dcid' => null]],
            'wrong persona field' => [['dcid' => 81234]],
            'boolean' => [['ps_dcid' => true]],
            'zero' => [['ps_dcid' => '0']],
            'negative' => [['ps_dcid' => -1]],
            'non-numeric' => [['ps_dcid' => 'invalid']],
            'out of range' => [['ps_dcid' => '9223372036854775808']],
            'conflicting' => [['ps_dcid' => 81234, 'usersDCID' => 81235]],
        ];
    }

    #[DataProvider('invalidIdentifiers')]
    public function test_an_email_alone_cannot_identify_a_user(array $claims): void
    {
        $user = $this->createUser();
        $this->assertRejected($claims + ['persona' => 'staff', 'email' => $user->email]);
    }

    public function test_valid_staff_sign_in_syncs_the_right_school_and_tenant(): void
    {
        $other = Tenant::factory()->testing()->create(['domain' => 'other.example.test']);
        $foreign = $other->users()->save(User::factory()->make(['sis_id' => 81234]));
        $foreignBefore = $foreign->fresh()->getAttributes();
        PowerSchool::shouldReceive('pq')->once()
            ->with('com.archboard.sonarfms.staff.schools', ['dcid' => 81234])
            ->andReturn(new Response(['schools' => [['schoolid' => $this->school->school_number]]], 'schools'));

        $this->signInWithClaims([
            'persona' => 'staff', 'ps_dcid' => '81234', 'email' => 'Staff@Example.test',
        ])->assertRedirect('/home')->assertSessionMissing('ps_oidc_nonce');

        $user = User::where('sis_id', 81234)->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('staff@example.test', $user->email);
        $this->assertSame($this->tenant->id, $user->tenant_id);
        $this->assertSame($this->school->id, $user->school_id);
        $this->assertTrue($user->isA('staff'));
        $this->assertSame($foreignBefore, $foreign->fresh()->getAttributes());
    }

    public function test_existing_parent_is_matched_by_guardian_id_and_keeps_their_school(): void
    {
        $user = $this->createUser(['guardian_id' => 81234]);
        PowerSchool::shouldReceive('pq')->once()
            ->with('com.archboard.sonarfms.guardian.contactid', ['guardianid' => 81234])
            ->andReturn(new Response([], 'contact'));

        $this->signInWithClaims([
            'persona' => 'parent', 'ps_dcid' => 81234, 'dcid' => '081234', 'email' => 'Parent@Example.test',
        ])->assertRedirect('/home');

        $this->assertAuthenticatedAs($user);
        $this->assertSame('parent@example.test', $user->refresh()->email);
        $this->assertSame($this->school->id, $user->school_id);
        $this->assertTrue($user->isA('contact'));
    }

    private function assertRejected(array $claims): void
    {
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql)) {
                $writes++;
            }
        });

        $this->signInWithClaims($claims)->assertForbidden()->assertSessionMissing('ps_oidc_nonce');
        Http::assertSentCount(2);
        $this->assertGuest();
        $this->assertSame(0, $writes);
    }
}
