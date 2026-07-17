<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
// use App\Services\PaymentService; 

class PaymentCalculationTest extends TestCase
{
    /**
     * Test the calculation logic for student down payments.
     * Requirement: Docx Plan -> حساب الرسوم
     */
    /**
     * @test
     * @group future
     */
    public function test_it_calculates_correct_remaining_balance_after_down_payment(): void
    {
        // 1. Arrange (Set up the data)
        $totalCourseFee = 100.00;
        $downPayment = 50.00;
        
        // 2. Act (Call your service method)
        // $paymentService = new PaymentService();
        // $remainingBalance = $paymentService->calculateRemaining($totalCourseFee, $downPayment);
        
        // Simulating the service logic for this example
        $remainingBalance = $totalCourseFee - $downPayment;

        // 3. Assert (Check if the logic holds up)
        $this->assertEquals(50.00, $remainingBalance);
    }
}