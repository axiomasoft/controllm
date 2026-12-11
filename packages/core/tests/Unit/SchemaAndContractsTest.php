<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Database\SchemaSql;
use ControLlm\Errors\ControLlmErrorCode;
use ControLlm\Errors\ControLlmProblemDefinitions;
use Packman\Config\Data\TablePrefix;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

it('generates canonical SchemaSql triggers with safe identifier lengths up to 8-char prefix', function (): void {
    foreach (['llm_', 'cllm_', 'abcdefg_'] as $rawPrefix) {
        $prefix = new TablePrefix($rawPrefix);
        $identitySql = SchemaSql::requestIdentityGuard($prefix);
        $revisionSql = SchemaSql::routingPolicyRevision($prefix);
        $scopeSql = SchemaSql::callScopeGuard($prefix);

        expect($identitySql)
            ->toContain("CREATE OR REPLACE FUNCTION {$rawPrefix}request_identity_guard()")
            ->toContain("ELSIF TG_TABLE_NAME = '{$rawPrefix}financial_actions' THEN")
            ->toContain("RAISE EXCEPTION 'Financial actions are append-only'")
            ->toContain("RAISE EXCEPTION 'controllm: identity guard attached to unexpected table %'")
            ->not->toContain("'wire_fingerprint'");

        expect($revisionSql)
            ->toContain("CREATE OR REPLACE FUNCTION {$rawPrefix}routing_policy_revision()")
            ->toContain("CREATE OR REPLACE TRIGGER {$rawPrefix}routing_policy_revision");

        expect($scopeSql)
            ->toContain("CREATE OR REPLACE FUNCTION {$rawPrefix}call_scope_guard()")
            ->toContain("RAISE EXCEPTION 'controllm: spend scope is immutable'");

        expect(strlen("{$rawPrefix}routing_policies_criteria_schema_version_check"))->toBeLessThanOrEqual(63)
            ->and(strlen("{$rawPrefix}call_scopes_physical_call_id_foreign"))->toBeLessThanOrEqual(63);
    }
});

it('registers RFC 9457 problem definitions for every ControLlmErrorCode', function (): void {
    $definitions = iterator_to_array((new ControLlmProblemDefinitions)->definitions());

    expect($definitions)->toHaveCount(count(ControLlmErrorCode::cases()));
});

it('contains zero domain-specific identifiers or host namespace imports in packages/core', function (): void {
    $root = dirname(__DIR__, 2);
    $scanDirs = [$root.'/src', $root.'/config', $root.'/database', $root.'/resources'];
    $forbidden = '/\b(agelto|smeta|estimate|zakupki|eis|44fz|prc_[a-z_]+)\b/i';

    foreach ($scanDirs as $dir) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            expect($contents)->toBeString();
            expect(preg_match($forbidden, (string) $contents))->toBe(0, "Domain leak in {$file->getPathname()}");
            expect(str_contains((string) $contents, 'App\\'))->toBeFalse("App\\ import in {$file->getPathname()}");
            expect(str_contains((string) $contents, 'Proxyma\\'))->toBeFalse("Proxyma\\ import in {$file->getPathname()}");
            expect(str_contains((string) $contents, 'Filament\\'))->toBeFalse("Filament\\ import in {$file->getPathname()}");
        }
    }
});
