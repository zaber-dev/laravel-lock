<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Tests\Feature;

use Illuminate\Support\ServiceProvider;
use ZaberDev\Lock\LockServiceProvider;
use ZaberDev\Lock\Tests\TestCase;

class ServiceProviderTest extends TestCase
{
    public function test_it_registers_publishing_groups_for_skills(): void
    {
        $publishes = ServiceProvider::pathsToPublish(LockServiceProvider::class, 'locks-skill');

        $this->assertNotEmpty($publishes);
        $source = array_key_first($publishes);
        $this->assertStringContainsString('resources/boost/skills/laravel-lock', str_replace('\\', '/', $source));
    }

    public function test_auto_publish_boost_skill_when_ai_skills_dir_exists(): void
    {
        $baseSkillsDir = $this->app->basePath('.ai/skills');
        $destination = $this->app->basePath('.ai/skills/laravel-lock');

        // Ensure clean state
        if (is_dir($baseSkillsDir)) {
            $this->app['files']->deleteDirectory($baseSkillsDir);
        }

        // Create base .ai/skills directory to simulate Laravel Boost / AI setup
        $this->app['files']->makeDirectory($baseSkillsDir, 0755, true);

        // Re-boot the service provider to trigger auto-publish
        $provider = new LockServiceProvider($this->app);
        $provider->boot();

        $this->assertFileExists($destination . '/SKILL.md');

        // Clean up after test
        if (is_dir($baseSkillsDir)) {
            $this->app['files']->deleteDirectory($baseSkillsDir);
        }
    }
}
