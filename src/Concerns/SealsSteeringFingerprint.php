<?php

namespace Splicewire\Beam\Media\Concerns;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use Splicewire\Composition\Steering\ResolvedSteering;

/**
 * The steering fingerprint (R10), sealed into `params` at the one write point every medium shares.
 *
 * Every `provider_media_jobs` row carries `params.steering_fingerprint`: the resolved steering's
 * `{axes: {axis: {key, hash}}, dials?}` when the take was steered, and an EXPLICIT `null` when it was not.
 * Explicit, because an absent key cannot tell "this take was unsteered" from "this row was written by a path
 * that never thought about steering", and only the first is a fact a replay can rely on. An EMPTY fingerprint
 * (`{axes: {}}`, no dials) is normalized to that same `null`: it says nothing a `null` does not, and two
 * spellings of "unsteered" are one too many for a reader to compare.
 *
 * WHY A TRAIT BOOT AND NOT `booted()`. The medium subclasses override `booted()` without calling the parent
 * (tower's video job stamps its medium there; the music satellite's produced take does the same), so a
 * hook registered in the base class's `booted()` would silently skip exactly the rows it exists for. Eloquent
 * calls `boot<TraitName>()` once per concrete class for every trait in its hierarchy, whatever `booted()`
 * does, so the hook below holds for the base class and every subclass alike.
 *
 * The hook only ever ADDS the key. A writer that sealed its own fingerprint keeps it byte for byte: `params`
 * is sealed at submit, and this hook is part of that submit, not a later rewrite of it.
 *
 * @mixin Model
 */
trait SealsSteeringFingerprint
{
    /** The `params` key the fingerprint is sealed under. */
    public const STEERING_FINGERPRINT = 'steering_fingerprint';

    public static function bootSealsSteeringFingerprint(): void
    {
        static::creating(static function (Model $job): void {
            $params = $job->getAttribute('params');
            $params = is_array($params) ? $params : [];

            $params[self::STEERING_FINGERPRINT] = array_key_exists(self::STEERING_FINGERPRINT, $params)
                ? self::normalizeSteeringFingerprint($params[self::STEERING_FINGERPRINT])
                : null;

            $job->setAttribute('params', $params);
        });
    }

    /**
     * Seal the steering that produced this take. Before the row is written only: `params` is what was SENT,
     * and a fingerprint added after the take exists would claim a steering the provider never saw.
     *
     * Passing `null` (or a steering with no surviving contribution and no dials) records an unsteered take.
     */
    public function sealSteering(?ResolvedSteering $steering): static
    {
        if ($this->exists) {
            throw new LogicException('A take\'s steering is sealed at submit; this row has already been written.');
        }

        $params = $this->getAttribute('params');
        $params = is_array($params) ? $params : [];
        $params[self::STEERING_FINGERPRINT] = self::fingerprintOf($steering);
        $this->setAttribute('params', $params);

        return $this;
    }

    /**
     * The sealed fingerprint, or null for an unsteered take. A value that is not a fingerprint array (an
     * opaque string written before the shape settled) reads as null rather than as a fingerprint it is not.
     *
     * @return array<string, mixed>|null
     */
    public function steeringFingerprint(): ?array
    {
        $params = $this->getAttribute('params');
        $sealed = is_array($params) ? ($params[self::STEERING_FINGERPRINT] ?? null) : null;

        return is_array($sealed) ? self::normalizeSteeringFingerprint($sealed) : null;
    }

    /**
     * The fingerprint a steering seals as: null when there is no steering, or nothing in it survived.
     *
     * @return array<string, mixed>|null
     */
    public static function fingerprintOf(?ResolvedSteering $steering): ?array
    {
        return $steering === null ? null : self::normalizeSteeringFingerprint($steering->fingerprint());
    }

    /**
     * One spelling of "unsteered": an empty array, or one whose axes and dials are both empty, is null. Any
     * other value is kept exactly as written.
     */
    private static function normalizeSteeringFingerprint(mixed $fingerprint): mixed
    {
        if (! is_array($fingerprint)) {
            return $fingerprint;
        }

        $axes = $fingerprint['axes'] ?? [];
        $dials = $fingerprint['dials'] ?? [];
        $onlyShapeKeys = array_diff(array_keys($fingerprint), ['axes', 'dials']) === [];

        return $onlyShapeKeys && $axes === [] && $dials === [] ? null : $fingerprint;
    }
}
