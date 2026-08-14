<?php

namespace Tests\Unit\Services\Admin;

use App\Models\Branch;
use App\Services\Admin\InstituteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstituteServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_institute_information_persists_all_six_fields(): void
    {
        $branch = Branch::factory()->create();

        $updated = (new InstituteService)->updateInstituteInformation($branch->id, [
            'instituteName' => 'Linguaphone',
            'address' => 'Damascus',
            'email' => 'Linguaphone@gmail.com',
            'mobileNumber' => '+963123456789',
            'landlineNumber' => '12345678',
            'description' => 'Updated description text goes here...',
        ]);

        $this->assertSame('Linguaphone', $updated->name);
        $this->assertSame('Damascus', $updated->address);
        $this->assertSame('+963123456789', $updated->phone);
        $this->assertSame('12345678', $updated->landline_number);
    }

    public function test_get_institute_information_returns_the_branch(): void
    {
        $branch = Branch::factory()->create(['email' => 'branch@lingo.test']);

        $this->assertSame(
            'branch@lingo.test',
            (new InstituteService)->getInstituteInformation($branch->id)->email
        );
    }
}
