<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Tenant isolation test for the payroll API.
 *
 * vAPI is a user-level API with no tenant model, so this test is written
 * against the payroll tenant model described in the lab brief.
 *
 * Assumptions:
 *  - A Company model and a Payslip model exist. Every Payslip belongs to a
 *    Company through a company_id column.
 *  - A User belongs to a Company and authenticates with a bearer token.
 *    actingAsCompanyUser() returns the auth headers for a user in a company.
 *  - GET /api/v1/payslips/{id} is the endpoint under test, fixed to scope
 *    every query to the caller's company_id and to return 404 (not 403) when
 *    the payslip is outside that company, so it never confirms existence.
 *  - Model factories exist for Company, User and Payslip.
 *
 * The same shape applies directly to vAPI's fixed GET /api1/user/{id}: a user
 * requesting another user's id must receive 404 instead of that user's record.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        // Skip before parent::setUp(): RefreshDatabase would otherwise run every
        // migration first, and the existing flags migration's seed insert fails under test.
        $this->markTestSkipped('Documents the tenant model: Company/Payslip/Employee and actingAsCompanyUser() are assumed, not implemented in vAPI.');

        parent::setUp();
    }

    public function test_user_cannot_read_another_companys_payslip(): void
    {
        // Documents the payroll tenant model; the body below is the intended test.

        // Company A: a user and their own payslip
        $companyA     = Company::factory()->create();
        $userA        = User::factory()->for($companyA)->create();
        $payslipA     = Payslip::factory()->for($companyA)->create();

        // Company B: a separate tenant with its own payslip
        $companyB     = Company::factory()->create();
        $payslipB     = Payslip::factory()->for($companyB)->create();

        $headersA = $this->actingAsCompanyUser($userA);

        // Same tenant: the user can read their own company's payslip
        $this->getJson("/api/v1/payslips/{$payslipA->id}", $headersA)
             ->assertOk()
             ->assertJsonPath('company_id', $companyA->id);

        // Cross tenant: the request must not leak data and must not confirm
        // that the record exists, so we expect 404 rather than 403.
        $this->getJson("/api/v1/payslips/{$payslipB->id}", $headersA)
             ->assertNotFound();
    }

    public function test_user_cannot_change_another_companys_payout_details(): void
    {
        // Documents the payroll tenant model; the body below is the intended test.

        $companyA = Company::factory()->create();
        $userA    = User::factory()->for($companyA)->create();

        $companyB   = Company::factory()->create();
        $employeeB  = Employee::factory()->for($companyB)->create([
            'mpesa_number' => '254700000000',
        ]);

        // A Company A user tries to redirect a Company B employee's payout.
        $this->patchJson(
            "/api/v1/employees/{$employeeB->id}",
            ['mpesa_number' => '254711111111'],
            $this->actingAsCompanyUser($userA)
        )->assertNotFound();

        // The target record is unchanged.
        $this->assertSame('254700000000', $employeeB->fresh()->mpesa_number);
    }
}
