<?php

namespace Splicewire\Beam\Media\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Spatie\ModelStatus\Status;
use Splicewire\Beam\Media\Models\ProviderMediaJob;
use Splicewire\Beam\Media\Takes\ProducedNodeTakeReader;
use Splicewire\Composition\Steering\ResolvedSteering;
use Splicewire\Composition\Steering\SteeringContribution;

/**
 * R10: every take carries its steering fingerprint, or an explicit null, whichever medium wrote it. Each
 * assertion names the gap it closes — a subclass that skips the hook, a writer's own seal being rewritten, two
 * spellings of "unsteered".
 */
class SteeringFingerprintSealTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['model-status.status_model' => Status::class]);
        Schema::create('statuses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('reason')->nullable();
            $table->uuidMorphs('model');
            $table->timestamps();
        });
        $migration = require __DIR__.'/../database/migrations/shared/create_provider_media_jobs_table.php.stub';
        $migration->up();
    }

    public function test_an_unsteered_take_seals_an_explicit_null_not_an_absent_key(): void
    {
        $job = ProviderMediaJob::create(['medium' => 'image', 'model' => 'img-v1', 'provider' => 'test-provider', 'params' => ['prompt' => 'a lighthouse']]);

        $params = $job->fresh()->params;

        $this->assertArrayHasKey(ProviderMediaJob::STEERING_FINGERPRINT, $params);
        $this->assertNull($params[ProviderMediaJob::STEERING_FINGERPRINT]);
        $this->assertSame('a lighthouse', $params['prompt']);
    }

    public function test_a_row_written_with_no_params_at_all_still_carries_the_key(): void
    {
        $job = ProviderMediaJob::create(['medium' => 'video', 'model' => 'vid-v1', 'provider' => 'test-provider']);

        $this->assertSame([ProviderMediaJob::STEERING_FINGERPRINT => null], $job->fresh()->params);
    }

    /**
     * The medium subclasses override `booted()` without calling the parent. A hook in the base `booted()` would
     * skip every one of them; the trait boot does not.
     */
    public function test_a_subclass_that_overrides_booted_is_still_sealed(): void
    {
        $job = MediumStampingJob::create(['model' => 'vid-v1', 'provider' => 'test-provider', 'params' => []]);

        $fresh = ProviderMediaJob::query()->findOrFail($job->id);

        $this->assertSame('video', $fresh->medium);
        $this->assertSame([ProviderMediaJob::STEERING_FINGERPRINT => null], $fresh->params);
    }

    public function test_a_steered_take_seals_the_resolved_fingerprint(): void
    {
        $steering = $this->steering();

        $job = (new ProviderMediaJob(['medium' => 'image', 'model' => 'img-v1', 'provider' => 'test-provider', 'params' => ['prompt' => 'p']]))
            ->sealSteering($steering);
        $job->save();

        $sealed = $job->fresh()->params[ProviderMediaJob::STEERING_FINGERPRINT];

        $this->assertSame($steering->fingerprint(), $sealed);
        $this->assertSame(['image.palette'], array_keys($sealed['axes']));
        $this->assertSame(64, strlen($sealed['axes']['image.palette']['hash']));
    }

    /** A writer that sealed its own fingerprint keeps it byte for byte; the hook adds, never rewrites. */
    public function test_a_writers_own_seal_is_kept_verbatim(): void
    {
        $own = ['axes' => ['music.angle' => ['key' => 'warm', 'hash' => str_repeat('a', 64)]]];

        $job = ProviderMediaJob::create(['medium' => 'music', 'model' => 'm', 'provider' => 'p', 'params' => [ProviderMediaJob::STEERING_FINGERPRINT => $own, 'seed' => 4]]);

        $this->assertSame([ProviderMediaJob::STEERING_FINGERPRINT => $own, 'seed' => 4], $job->fresh()->params);
    }

    public function test_an_empty_fingerprint_is_the_same_null_as_no_steering(): void
    {
        $emptySteering = (new ProviderMediaJob(['medium' => 'image', 'model' => 'm', 'provider' => 'p']))->sealSteering(new ResolvedSteering);
        $emptySteering->save();
        $writtenEmpty = ProviderMediaJob::create(['medium' => 'image', 'model' => 'm', 'provider' => 'p', 'params' => [ProviderMediaJob::STEERING_FINGERPRINT => ['axes' => []]]]);

        $this->assertNull($emptySteering->fresh()->params[ProviderMediaJob::STEERING_FINGERPRINT]);
        $this->assertNull($writtenEmpty->fresh()->params[ProviderMediaJob::STEERING_FINGERPRINT]);
        $this->assertNull(ProviderMediaJob::fingerprintOf(null));
        $this->assertNull(ProviderMediaJob::fingerprintOf(new ResolvedSteering));
    }

    public function test_dials_alone_are_a_steering_not_an_empty_fingerprint(): void
    {
        $this->assertSame(['axes' => [], 'dials' => ['seed' => 7]], ProviderMediaJob::fingerprintOf((new ResolvedSteering)->withDials(['seed' => 7])));
    }

    public function test_a_written_take_cannot_be_resealed(): void
    {
        $job = ProviderMediaJob::create(['medium' => 'image', 'model' => 'm', 'provider' => 'p']);

        $this->expectException(LogicException::class);

        $job->sealSteering($this->steering());
    }

    public function test_the_take_reader_returns_the_sealed_fingerprint_and_null_for_an_unsteered_take(): void
    {
        $node = $this->node();
        $steering = $this->steering();
        $steered = (new ProviderMediaJob(['produced_type' => $node->getMorphClass(), 'produced_id' => $node->getKey(), 'medium' => 'image', 'model' => 'm', 'provider' => 'p', 'created_at' => '2026-12-14 01:00:00']))
            ->sealSteering($steering);
        $steered->save();
        ProviderMediaJob::create(['produced_type' => $node->getMorphClass(), 'produced_id' => $node->getKey(), 'medium' => 'image', 'model' => 'm', 'provider' => 'p', 'created_at' => '2026-12-14 00:00:00']);
        ProviderMediaJob::create(['produced_type' => $node->getMorphClass(), 'produced_id' => $node->getKey(), 'medium' => 'music', 'model' => 'm', 'provider' => 'p', 'params' => [ProviderMediaJob::STEERING_FINGERPRINT => 'sha256:legacy'], 'created_at' => '2026-12-13 00:00:00']);

        $takes = (new ProducedNodeTakeReader($node, fn (): bool => true))->read((string) $node->getKey())->data;

        $this->assertCount(3, $takes);
        $this->assertSame($steering->fingerprint(), $takes[0]->fingerprint);
        $this->assertNull($takes[1]->fingerprint);
        $this->assertNull($takes[2]->fingerprint, 'An opaque legacy string is not a fingerprint the reader can vouch for.');
    }

    private function steering(): ResolvedSteering
    {
        return new ResolvedSteering([
            new SteeringContribution('image.palette', 'dusk', ['text' => 'muted violet and amber'], 10, '$'),
        ]);
    }

    private function node(): Model
    {
        $node = new class extends Model
        {
            protected $keyType = 'string';

            public function getMorphClass(): string
            {
                return 'seal-test-node';
            }
        };
        $node->setRawAttributes(['id' => '019a8000-0000-7000-8000-0000000000aa']);
        $node->exists = true;

        return $node;
    }
}

/** A medium subclass shaped like the hosts' own: its `booted()` stamps the medium and never calls the parent. */
class MediumStampingJob extends ProviderMediaJob
{
    protected static function booted(): void
    {
        static::creating(static function (self $job): void {
            $job->medium = 'video';
        });
    }
}
