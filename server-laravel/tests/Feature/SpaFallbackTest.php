<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * routes/web.php's SPA fallback: React-router screens get index.html with a
 * 200, anything else gets the same index.html (so the app's own "Page not
 * found" screen renders) but with a real 404 status.
 */
class SpaFallbackTest extends TestCase
{
    private string $indexPath;

    private ?string $originalIndex = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexPath = public_path('index.html');
        if (is_file($this->indexPath)) {
            $this->originalIndex = file_get_contents($this->indexPath);
        } else {
            file_put_contents($this->indexPath, '<!doctype html><title>test</title><div id="root"></div>');
        }
    }

    protected function tearDown(): void
    {
        if ($this->originalIndex === null && is_file($this->indexPath)) {
            unlink($this->indexPath);
        }

        parent::tearDown();
    }

    public function test_known_spa_routes_return_the_app_with_200(): void
    {
        foreach (['/', '/login', '/dashboard', '/cases', '/cases/new', '/cases/0f6c4c2e-1111-4a5b-9c0d-123456789abc', '/arbitrators/12', '/audit-log'] as $path) {
            $this->get($path)
                ->assertStatus(200)
                ->assertSee('<div id="root">', false)
                ->assertHeader('Cache-Control', 'must-revalidate, no-cache, private');
        }
    }

    public function test_unknown_paths_return_the_app_with_a_real_404(): void
    {
        foreach (['/this-page-does-not-exist', '/cases/123/extra', '/wp-login.php', '/dashboard/old'] as $path) {
            // Still the SPA itself - not an empty body - so the app can render its own 404 screen.
            $this->get($path)
                ->assertStatus(404)
                ->assertSee('<div id="root">', false);
        }
    }

    public function test_api_paths_never_fall_through_to_the_app(): void
    {
        $this->getJson('/api/no-such-endpoint')
            ->assertStatus(404)
            ->assertJson(['error' => 'Not found']);
    }
}
