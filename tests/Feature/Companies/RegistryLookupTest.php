<?php

namespace Tests\Feature\Companies;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Services\CommercialRegister;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Filling a new company's details from the commercial register.
 *
 * The fixture reproduces the shape of a real answer: the register returns the
 * current state of a deed as rendered HTML, one fragment per numbered field,
 * with contact details appended to the address line.
 */
class RegistryLookupTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'portal.registryagency.bg/CR/api/Deeds/*';

    #[Test]
    public function it_reads_the_name_seat_and_representative_from_a_deed(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->deed())]);

        $company = app(CommercialRegister::class)->lookup('206777328');

        $this->assertNotNull($company);
        $this->assertSame('206777328', $company->eik);
        $this->assertSame('Орбитал Софт ЕООД', $company->name);
        $this->assertSame('София', $company->city);
        $this->assertSame('р-н Връбница, ж.к. Връбница 2, бл. 632, вх. В, ап. 27', $company->address);
        $this->assertSame('Цветан Филипов Цаков', $company->mol);
        $this->assertSame('Еднолично дружество с ограничена отговорност', $company->legalForm);
    }

    /**
     * Companies registered before 2008 carry their old court case number in
     * the identifier field, on a line of its own.
     */
    #[Test]
    public function it_accepts_a_deed_that_records_the_former_court_case(): void
    {
        $deed = $this->deed();
        $deed['sections'][0]['subDeeds'][0]['groups'][0]['fields'][0]['htmlData'] =
            '<p>206777328<br/>Фирмено дело: 34241/1992 110</p>';

        Http::fake([self::ENDPOINT => Http::response($deed)]);

        $this->assertSame('206777328', app(CommercialRegister::class)->lookup('206777328')?->eik);
    }

    /**
     * The portal answers 200 with an empty body for a deed it does not hold.
     */
    #[Test]
    public function an_empty_answer_means_no_such_company(): void
    {
        Http::fake([self::ENDPOINT => Http::response('')]);

        $this->assertNull(app(CommercialRegister::class)->lookup('206777328'));
    }

    #[Test]
    public function a_malformed_identifier_is_never_sent_to_the_register(): void
    {
        Http::fake();

        $this->assertNull(app(CommercialRegister::class)->lookup('12345'));

        Http::assertNothingSent();
    }

    #[Test]
    public function the_endpoint_hands_the_details_to_the_form(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->deed())]);

        $this->actingAs(User::factory()->accountant()->create())
            ->getJson(route('accountant.companies.lookup', ['eik' => '206777328']))
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('company.name', 'Орбитал Софт ЕООД')
            ->assertJsonPath('company.city', 'София')
            ->assertJsonPath('taken', false);
    }

    #[Test]
    public function it_warns_when_a_visible_company_is_already_in_the_portal_without_exposing_other_firms(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->deed())]);

        $company = Company::factory()->create(['eik' => '206777328']);
        $assignedAccountant = User::factory()->accountant()->create();
        $unassignedAccountant = User::factory()->accountant()->create();
        $superadmin = User::factory()->superadmin()->create();

        $company->users()->attach($assignedAccountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $this->actingAs($unassignedAccountant)
            ->getJson(route('accountant.companies.lookup', ['eik' => '206777328']))
            ->assertOk()
            ->assertJsonPath('taken', false);

        $this->actingAs($assignedAccountant)
            ->getJson(route('accountant.companies.lookup', ['eik' => '206777328']))
            ->assertOk()
            ->assertJsonPath('taken', true);

        $this->actingAs($superadmin)
            ->getJson(route('superadmin.companies.lookup', ['eik' => '206777328']))
            ->assertOk()
            ->assertJsonPath('taken', true);
    }

    /**
     * Throttling is not an answer about the company: the accountant should
     * try again rather than type everything in by hand.
     */
    #[Test]
    public function throttling_is_reported_as_a_temporary_failure(): void
    {
        Http::fake([self::ENDPOINT => Http::response('', 429)]);

        $this->actingAs(User::factory()->accountant()->create())
            ->getJson(route('accountant.companies.lookup', ['eik' => '206777328']))
            ->assertStatus(503)
            ->assertJsonStructure(['message']);
    }

    #[Test]
    public function a_client_may_not_look_companies_up(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->client()->create())
            ->getJson(route('accountant.companies.lookup', ['eik' => '206777328']))
            ->assertForbidden();
    }

    #[Test]
    public function the_same_company_is_only_fetched_once(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->deed())]);

        $register = app(CommercialRegister::class);
        $first = $register->lookup('206777328');
        $second = $register->lookup('206777328');

        Http::assertSentCount(1);
        $this->assertSame($first?->toArray(), $second?->toArray());

        // Only the parsed 6-field DTO array is cached — never the raw deed HTML.
        $cached = Cache::get('registry:v2:206777328');
        $this->assertIsArray($cached);
        $this->assertSame(['eik', 'name', 'city', 'address', 'mol', 'legal_form'], array_keys($cached));
    }

    #[Test]
    public function empty_answers_are_cached_and_transient_errors_are_not_cached(): void
    {
        Http::fake([
            self::ENDPOINT => Http::sequence()
                ->push('', 200)
                ->push('', 429)
                ->push($this->deed(), 200),
        ]);

        $register = app(CommercialRegister::class);

        // Empty response is cached using the false sentinel so the second call makes no HTTP request.
        $this->assertNull($register->lookup('206777328'));
        $this->assertNull($register->lookup('206777328'));
        $this->assertFalse(Cache::get('registry:v2:206777328'));
        Http::assertSentCount(1);

        // A transient 429 throws RegistryUnavailable without caching, so a retry succeeds.
        $accountant = User::factory()->accountant()->create();
        $this->actingAs($accountant)
            ->getJson(route('accountant.companies.lookup', ['eik' => '206777329']))
            ->assertStatus(503);

        $this->assertFalse(Cache::has('registry:v2:206777329'));
    }

    #[Test]
    public function lookup_is_throttled_in_its_own_named_bucket_and_handles_non_scalar_eik(): void
    {
        Http::fake([self::ENDPOINT => Http::response('')]);

        $accountant = User::factory()->accountant()->create();

        // Non-scalar eik query must return {found: false} rather than 500.
        $this->actingAs($accountant)
            ->getJson(route('accountant.companies.lookup').'?eik[]=206777328')
            ->assertOk()
            ->assertJsonPath('found', false);

        for ($i = 0; $i < 29; $i++) {
            $this->actingAs($accountant)
                ->getJson(route('accountant.companies.lookup', ['eik' => '12345']))
                ->assertOk();
        }

        // 31st request within a minute hits companies-lookup throttle (30/min).
        $this->actingAs($accountant)
            ->getJson(route('accountant.companies.lookup', ['eik' => '12345']))
            ->assertStatus(429);

        // Separate named limiter: companies-write is unaffected by companies-lookup exhaustion.
        $this->actingAs($accountant)
            ->postJson(route('accountant.companies.store'), [
                'name' => '',
                'eik' => '123456789',
            ])
            ->assertStatus(422);
    }

    /**
     * @return array<string, mixed>
     */
    private function deed(): array
    {
        $field = fn (string $code, string $html): array => [
            'nameCode' => $code,
            'htmlData' => "<div class='record-container'><p class='field-text'>{$html}</p></div>",
        ];

        return [
            'deedStatus' => 1,
            'companyName' => 'Орбитал Софт',
            'uic' => '206777328',
            'legalForm' => 10,
            'fullName' => '"Орбитал Софт" ЕООД',
            'sections' => [
                [
                    'nameCode' => 'CR_GL_GENERAL_STATUS_L',
                    'subDeeds' => [
                        [
                            'subUIC' => '0016',
                            'groups' => [
                                [
                                    'nameCode' => 'CR_GL_MAIN_CIRCUMSTANCES_L',
                                    'fields' => [
                                        $field('CR_F_1_L', '206777328'),
                                        $field('CR_F_2_L', 'Орбитал Софт'),
                                        $field('CR_F_3_L', 'Еднолично дружество с ограничена отговорност'),
                                        $field('CR_F_5_L', implode('<br />', [
                                            'Държава: БЪЛГАРИЯ',
                                            'Област: София (столица), Община: Столична',
                                            'Населено място: гр. София, п.к. 1231',
                                            'р-н Връбница',
                                            'ж.к. Връбница 2, бл. 632, вх. В, ап. 27 Интернет страница: '
                                                .'<a href="http://www.pixadoro.com">www.pixadoro.com</a>',
                                        ])),
                                        $field('CR_F_7_L', 'Цветан Филипов Цаков, Държава: БЪЛГАРИЯ'),
                                        $field('CR_F_23_L', 'Цветан Филипов Цаков, Държава: БЪЛГАРИЯ'),
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
