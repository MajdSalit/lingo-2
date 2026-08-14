<?php

namespace Tests\Unit\Decorators;

use App\Decorators\Admin\ProfileService\CachedProfileService;
use App\Interfaces\Admin\ProfileServiceInterface;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CachedProfileServiceTest extends TestCase
{
    public function test_update_personal_information_forgets_the_cached_profile(): void
    {
        Cache::put('profile_5', 'stale');

        $inner = Mockery::mock(ProfileServiceInterface::class);
        $inner->shouldReceive('updatePersonalInformation')->once()->andReturn(new User);

        (new CachedProfileService($inner))->updatePersonalInformation(5, []);

        $this->assertNull(Cache::get('profile_5'));
    }

    public function test_update_avatar_forgets_the_cached_profile(): void
    {
        Cache::put('profile_5', 'stale');

        $inner = Mockery::mock(ProfileServiceInterface::class);
        $inner->shouldReceive('updateAvatar')->once()->andReturn(new User);

        (new CachedProfileService($inner))->updateAvatar(5, UploadedFile::fake()->create('a.jpg', 1));

        $this->assertNull(Cache::get('profile_5'));
    }

    public function test_reads_are_served_from_cache_on_the_second_call(): void
    {
        $inner = Mockery::mock(ProfileServiceInterface::class);
        $inner->shouldReceive('getPersonalInformation')->once()->andReturn(new User);

        $decorator = new CachedProfileService($inner);
        $decorator->getPersonalInformation(5);
        $decorator->getPersonalInformation(5);   // must NOT hit the inner service again

        $this->addToAssertionCount(1);
    }
}
