<?php

namespace Database\Seeders;

use App\Enums\AboutUsSection;
use App\Enums\MultimediaType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AboutUsSeeder extends Seeder
{
    private const COPY = [
        'hero' => ['Learn a language, change your world', 'Linguaphone has taught languages since 1998.'],
        'mission' => ['Our mission', 'To make high-quality language education accessible across Syria.'],
        'vision' => ['Our vision', 'A generation that communicates confidently in any language.'],
        'goals' => ['Our goals', 'Small classes, native-speaking instructors, internationally recognised certificates.'],
        'team' => ['Our team', 'Forty instructors across four branches.'],
    ];

    public function run(): void
    {
        $now = now();

        foreach (AboutUsSection::values() as $section) {
            [$header, $description] = self::COPY[$section];

            $sectionId = DB::table('about_us_sections')->insertGetId([
                'section_name' => $section,
                'section_header' => $header,
                'section_description' => $description,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('about_us_section_multimedia')->insert([
                [
                    'section_id' => $sectionId,
                    'type' => MultimediaType::IMAGE->value,
                    'file_url' => 'https://placehold.co/1200x600.png',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }
    }
}
