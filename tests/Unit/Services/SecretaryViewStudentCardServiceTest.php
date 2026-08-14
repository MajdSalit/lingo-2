<?php

namespace Tests\Unit\Services;

use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryViewStudentCard;
use App\Services\SecretaryServices\Student_Management\SecretaryViewStudentCardService;
use Tests\TestCase;

/**
 * SecretaryViewStudentCardService::Execute() is a placeholder that returns null —
 * the view-student-card feature is not implemented yet. These tests pin the current
 * behaviour so the day it gains a real body, they fail and get updated deliberately.
 */
class SecretaryViewStudentCardServiceTest extends TestCase
{
    public function test_execute_currently_returns_null(): void
    {
        $this->assertNull((new SecretaryViewStudentCardService)->Execute());
    }

    public function test_it_is_bound_to_its_interface_in_the_container(): void
    {
        $this->assertInstanceOf(
            SecretaryViewStudentCardService::class,
            app(ISecretaryViewStudentCard::class)
        );
    }
}
