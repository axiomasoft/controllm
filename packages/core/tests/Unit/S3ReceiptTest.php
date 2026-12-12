<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Errors\ReceiptUnavailable;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Filesystem\AwsS3V3Adapter;
use League\Flysystem\FilesystemAdapter;
use Mockery;
use Packman\Testkit\PackageTestCase;
use RuntimeException;

uses(PackageTestCase::class);

it('publishes receipts conditionally through the S3 client and checks the stored bytes', function (): void {
    $disk = Mockery::mock(AwsS3V3Adapter::class);
    $factory = Mockery::mock(Factory::class);
    $factory->allows('disk')->with('objects')->andReturn($disk);
    $client = Mockery::mock();
    $disk->allows('getAdapter')->andReturn(Mockery::mock(FilesystemAdapter::class));
    $disk->allows('getClient')->andReturn($client);
    $disk->allows('getConfig')->andReturn(['bucket' => 'bucket', 'options' => ['IfNoneMatch' => 'override', 'ServerSideEncryption' => 'AES256']]);
    $disk->allows('path')->with('r.gz')->andReturn('root/r.gz');
    $policies = new ReceiptPolicies;
    $policies->register('openai', new OpenAiReceiptPolicy);
    $store = new ReceiptStore($policies, coreOptions: new ControLlmOptions(connection: 'sqlite'), filesystem: $factory);
    $call = new ProviderCall(
        new AuthorizedProviderOperation('logical', 'physical', 1, 'token', 'owner', 1, 'reservation'),
        OperationPurpose::Generate, str_repeat('a', 64), str_repeat('b', 64),
        new PinnedLlmContext('openai', 'fixture', 'v1', 'test-model', 'catalog/1', [], []),
        'USD', 'period', '0.00000000', 'claimed', true, 'receipt', 'objects', 'r.gz', null, null, null,
    );
    $stored = null;
    $client->expects('putObject')->times(3)->andReturnUsing(function (array $request) use (&$stored): void {
        expect($request['IfNoneMatch'])->toBe('*')
            ->and($request['ServerSideEncryption'])->toBe('AES256')
            ->and($request['Bucket'])->toBe('bucket')
            ->and($request['Key'])->toBe('root/r.gz')
            ->and($request['ContentEncoding'])->toBe('gzip')
            ->and($request['Metadata']['receipt_schema_version'])->toBe('2');
        $stored ??= $request['Body'];
    });
    $disk->allows('exists')->with('r.gz')->andReturnTrue();
    $disk->allows('size')->with('r.gz')->andReturnUsing(function () use (&$stored): int {
        return strlen($stored);
    });
    $disk->allows('get')->with('r.gz')->andReturnUsing(function () use (&$stored) {
        return $stored;
    });
    $first = $store->put($call, 429, '{}', ['Retry-After' => '45']);
    expect($first->assessment->retryAfterSeconds)->toBe(45)
        ->and($store->put($call, 429, '{}', ['Retry-After' => '45'])->hash)->toBe($first->hash)
        ->and(fn (): VerifiedReceipt => $store->put($call, 200, '{}'))->toThrow(OperationDenied::class, 'immutable_receipt_conflict');
    $client->expects('putObject')->andThrow(new RuntimeException('unavailable'));
    expect(fn (): VerifiedReceipt => $store->put($call, 200, '{}'))->toThrow(ReceiptUnavailable::class);
});
