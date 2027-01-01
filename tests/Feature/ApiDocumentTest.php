<?php

declare(strict_types=1);

namespace Dskripchenko\LaravelAdminBoard\Tests\Feature;

use Dskripchenko\LaravelAdmin\Http\AdminApi;
use Dskripchenko\LaravelAdmin\Testing\Concerns\ActsAsAdmin;
use Dskripchenko\LaravelAdminBoard\Tests\TestCase;
use Dskripchenko\LaravelApi\Services\Linter\LintIssue;
use Dskripchenko\LaravelApi\Services\Linter\OpenApiLinter;

/**
 * The board calls are a controller of the panel's API, so the panel's
 * OpenAPI document lists them with what each one reads.
 */
final class ApiDocumentTest extends TestCase
{
    use ActsAsAdmin;

    /** @return array<string, mixed> */
    private function spec(): array
    {
        AdminApi::clearCache();

        return json_decode(json_encode(AdminApi::getOpenApiConfig('admin'), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_the_document_lists_the_four_calls_behind_the_panel_session(): void
    {
        $paths = $this->spec()['paths'];

        foreach (['snapshot', 'batches', 'poll', 'presence'] as $action) {
            $this->assertArrayHasKey('/admin/board_sync/'.$action, $paths);
            $this->assertSame([['AdminSession' => []]], $paths['/admin/board_sync/'.$action]['post']['security']);
        }
    }

    public function test_the_document_says_what_each_call_reads(): void
    {
        $paths = $this->spec()['paths'];
        $body = fn (string $action): array => array_values($paths['/admin/board_sync/'.$action]['post']['requestBody']['content'])[0]['schema'];

        $this->assertSame(['board'], array_keys($body('snapshot')['properties']));
        $this->assertSame(['board', 'client', 'cseq', 'ops'], array_keys($body('batches')['properties']));
        $this->assertSame(['board', 'after'], array_keys($body('poll')['properties']));
        $this->assertSame(['board', 'client', 'cursor', 'selection'], array_keys($body('presence')['properties']));
        $this->assertSame(['board', 'client', 'cseq', 'ops'], $body('batches')['required']);
    }

    public function test_the_linter_finds_nothing_to_say(): void
    {
        AdminApi::clearCache();

        $issues = (new OpenApiLinter)->lintVersionList(['admin' => AdminApi::class]);

        $this->assertSame([], array_map(
            static fn (LintIssue $i): string => "{$i->severity} {$i->rule} {$i->where}: {$i->message}",
            $issues,
        ));
    }
}
