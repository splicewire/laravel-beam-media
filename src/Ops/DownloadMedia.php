<?php

namespace Splicewire\Beam\Media\Ops;

use Illuminate\Http\Request;
use Splicewire\Beam\Http\Particle\ParticleOperationController;
use Splicewire\Beam\Media\Delivery\MediaFileDelivery;
use Splicewire\Beam\Media\Models\Media;
use Splicewire\Beam\Particle\Attributes\ParticleOp;
use Splicewire\Beam\Particle\OperationKind;
use Splicewire\Beam\Routing\HttpMethod;
use Splicewire\Beam\Routing\IdConstraint;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The FIRST real `#[ParticleOp]` consumer in the estate (HTTP-10 / ADR-0160). A `kind: Read` op mounted at
 * `GET /media/{uuid}/op/download` (via `Route::particleOps`) that streams the media file as an attachment
 * — Spatie's `Media::toResponse()` returns a Symfony {@see StreamedResponse}, and beam-core's
 * {@see ParticleOperationController::invoke} passes a Read op's return value
 * through UNTOUCHED (the default match arm), so the binary stream flows out unchanged (contract #5 — binary
 * stays a StreamedResponse; it is NOT flattened into the JSON envelope).
 *
 * Replaces the retired bespoke `MediaController::download` + the vestigial `media.content` inline route
 * (fork ③): the URL moves from `/media/{uuid}/download` to `/media/{uuid}/op/download` (the ③ trace found no
 * live caller). The op class is thin and self-contained — declaration + handler co-located, registered with
 * no provider glue by `Route::particleOps([DownloadMedia::class])`.
 */
#[ParticleOp(
    resource: 'media',
    name: 'download',
    kind: OperationKind::Read,
    // `ability: 'view'` on the resolved row: the download asks the decision `show` asks for the same row
    // (credential-scope 17). Streaming a row's bytes reads that row, so it takes that row's read decision.
    // There is no separate download name.
    //
    // It was `ability: false` (particle-write-surface 02, 2026-08-31), because `show`, `update` and
    // `destroy` on the same mount were also open then, and a gate on the weakest verb alone was theatre.
    // api-surface-coherence 147 bound Media's cascade policy (`BeamMediaServiceProvider`), which closed
    // those three verbs, so download was left as the one open verb on the resource. Under a scoped token
    // it asked no name: credential-scope 14 measured a 200 for a token carrying nothing.
    //
    // Through `AbilityResolver` this one string is both halves of fleet ADR 0006's rule. The principal
    // half is the cascade policy (`media.view`, or the host's Root bypass). Under a scoped token the token
    // half requires the token to carry `media.view` or the row's own per-record name; otherwise the
    // refusal is `credential_scope_name_not_carried`. `abilityModel` stays `null`, so the decision is asked
    // of this row, never subject-free.
    ability: 'view',
    // `input: false` — this operation accepts NO caller payload, declared rather than implied
    // (api-surface-coherence 68). Measured, not assumed: `handle()` never touches `$request`.
    // Enforced by `ParticleOperationController::rejectInput()`, so a request that carries one is
    // a 422 instead of a silent ignore.
    input: false,
    // The verb and the `{id}` shape moved off the mount and onto the declaration
    // (particle-operation-surface 14). Both were previously restated in
    // `~/Herd/splicewire-app/routes/tenant.php` as `['method' => 'get', 'idConstraint' => 'uuid']`,
    // where a host had to know that a media download is an idempotent read of a uuid-keyed row —
    // two facts this package owns and that host does not.
    method: HttpMethod::Get,
    idConstraint: IdConstraint::Uuid,
    // What this operation puts on the wire (particle-operation-surface 14). `output:` names a Data
    // class and is structurally silent about an endpoint that returns BYTES, so this published an
    // untyped 200 with no media type at all. {@see MediaFileDelivery} carries why the type is
    // `application/octet-stream` rather than the record's real one, and why there is no format axis.
    delivery: MediaFileDelivery::class,
)]
class DownloadMedia
{
    public static function handle(Media $media, Request $request, mixed $actor): StreamedResponse
    {
        return $media->toResponse($request);
    }
}
