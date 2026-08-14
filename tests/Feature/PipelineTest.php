<?php

namespace Tests\Feature;

use Tests\TestCase;

class PipelineTest extends TestCase
{
    /**
     * A basic sanity check to ensure GitHub Actions is working.
     */
    public function test_the_ci_pipeline_can_run_tests(): void
    {
        // If true is true, the pipeline works!
        $this->assertTrue(true);
    }
}
