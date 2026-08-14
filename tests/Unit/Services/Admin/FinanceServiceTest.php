<?php

namespace Tests\Unit\Services\Admin;

use App\Services\Admin\FinanceService;
use Tests\TestCase;

class FinanceServiceTest extends TestCase
{
    public function test_invoices_return_the_documented_contract_shape(): void
    {
        $result = (new FinanceService)->getAllInvoices(8);

        $this->assertArrayHasKey('items', $result);
        $this->assertArrayHasKey('pagination', $result);
        $this->assertSame('INV-001', $result['items'][0]['invoiceId']);
        $this->assertSame(8, $result['pagination']['pageSize']);
    }

    public function test_edit_salary_echoes_the_submitted_amount(): void
    {
        $result = (new FinanceService)->editSalary(15, ['amount' => 550, 'currency' => 'USD']);

        $this->assertSame(550, $result['amount']);
        $this->assertSame('USD', $result['currency']);
    }

    public function test_salaries_return_the_documented_contract_shape(): void
    {
        $result = (new FinanceService)->getSalaries([]);

        $this->assertArrayHasKey('items', $result);
        $this->assertArrayHasKey('pagination', $result);
        $this->assertArrayHasKey('employeeId', $result['items'][0]);
    }
}
