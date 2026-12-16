# Transcode jobs

Since tmesis `v0.6.0` a transcoder (or an origin by day) runs VOD transcode jobs: the
**push model**. Submit a source and where each output goes, then hear about it in
webhooks; `getTranscodeJob()` is the read for a missed webhook, not a polling loop.

```php
use AlexHackney\Tmesis\Data\Jobs\JobSource;
use AlexHackney\Tmesis\Data\Jobs\JobTarget;
use AlexHackney\Tmesis\Data\Jobs\Spec;
use AlexHackney\Tmesis\Data\Jobs\ThumbnailOpts;
use AlexHackney\Tmesis\Facades\Tmesis;

$job = Spec::make(JobSource::destinationRef('media', 'uploads/abc.mov'), idempotencyKey: $request->id)
    ->ladder('vod-1080p')
    ->target(
        JobTarget::hlsLadder('media', 'videos/941'),        // playlist.m3u8, rungs, captions under it
        JobTarget::audio('media', 'videos/941/audio.m4a'),  // one file: a key
        JobTarget::thumbnails('assets', 'thumbs/941'),      // its own bucket, its own target
    )
    ->thumbnails(ThumbnailOpts::make(intervalSeconds: 10, width: 640))
    ->callbackUrl(route('tmesis.webhooks.receive'))
    ->labels(['video_id' => '941']);

$accepted = Tmesis::node('transcode-atl-04')->transcodeJobs()->createTranscodeJob($job);
$accepted->created;   // true on 202 (queued now), false on 200 (a known key: the existing job)
```

- **`idempotency_key` is the retry handle, and it is required here.** Mint it from your
  own record (the transcode request's id), keep it, and resend the SAME `Spec` after a
  timeout: a known key answers `200` with the existing job, a completed one included,
  and queues nothing. The package never mints one for you.
- **Outputs come from targets.** `JobTarget::hlsLadder()`, `mp4()`, `thumbnails()` and
  `transcript()` take a `prefix`; `audio()` and `probe()` a `key`; each takes a
  `destination_ref` configured on the node or a `JobSignedTarget` your signer answers
  for. Every target names its output, so an output without a target (or the reverse)
  cannot be built. `hls_ladder` and `mp4` need `ladder()`. A presigned
  `JobSource::url()` is a credential: log `Spec::toRedactedArray()`, never `toArray()`.
- **You are the single scheduler per output prefix** (API.md 9.10). The node refuses
  `409 destination_busy` for a prefix a job or live stream on THAT node writes; it
  cannot see another node. Submit a prefix to one node at a time.
- **`callback_url` routes the job's `job.*` events AND its generations' `artifact.*`
  and `transfer.*` events**; without it they go to the node's `webhooks.url`.
- **Live work always wins.** A live publish evicts a running job back to `queued`
  (`JobQueued` `reason` `live_preempted`); evictions never fail a job, only `attempts`
  counts toward `jobs.max_attempts`. `getHealth()->jobs()->slots()` is how many jobs a
  box runs at once, and `hasFreeSlot()` is `running < slots`.
- **`503 encoder_unavailable` is the one `503` not to retry on that node** (tmesis
  `v0.9.0`): the box's pinned jobs encoder failed at boot, and it does not clear by
  waiting. It throws `EncoderUnavailableException`, a subclass of
  `UnavailableException`, so catch it FIRST and send the job to another box; queued
  jobs there stay queued and are never claimed.
- `501` on the POST (`NotImplementedException`) means the build has no job runner;
  `409 role_unsupported` an edge or `jobs.enabled` off; `429 queue_full`; the `422`
  codes `source_not_supported`, `output_not_supported`, `destination_not_supported`.

The five events are `JobQueued` (`reason()`, `attempts()`, `evictions()`), `JobStarted`
(`attempt()`, `backend()`), `JobProgress` (`outputs()` holds only what already
LANDED, so an early audio file arrives before the ladder), `JobCompleted`
(`encodeSeconds()`, `probe()`, `outputs()`) and `JobFailed`. They carry `job()`, not a
stream. **A cancel is `JobFailed` with `isCancelled()`** (the v1 set has no
`job.cancelled`): do not alert on it. `JobFailed::landed()` lists what had already
transferred; the node never deletes remotely, so removing those is yours.

`JobCompleted` is the payload for your completion service: every required output
landed, each `outputs()` entry naming its `generation()` and `url()`; an optional one
(`audio`, `thumbnails`, `transcript`) may carry an `error()` while the job completes.

**Nothing auto-releases.** Each output is a generation held on the transcoder until
you release it, exactly as a stream's are ([Routing and releasing
artifacts](./artifacts.md#routing-and-releasing-artifacts)). Release on each generation's
`transfer.completed`, which carries what the release names (`job.completed` does not:
its `outputs()` name each generation but no plan revision or inventory sha):

```php
use AlexHackney\Tmesis\Data\Artifacts\ReleaseRequest;
use AlexHackney\Tmesis\Events\TransferCompleted;
use AlexHackney\Tmesis\Facades\Tmesis;

Event::listen(TransferCompleted::class, function (TransferCompleted $event): void {
    $identity = $event->identity();

    if (! $identity->isJobGeneration()) {
        return;   // a stream generation: release it through artifacts()
    }

    Tmesis::node($event->node())->jobArtifacts()->releaseJobArtifact(
        $identity->jobId(), $identity->generation(),
        ReleaseRequest::make($event->planRevision(), $identity->inventorySha256(), 'copied'),
    );
});
```

Do it for every job generation you copied, or the transcoder's disk fills. The node filed
your targets as each generation's revision 1, so a release names revision 1 unless
you re-planned with `replaceJobTransferPlan()`. `cancelTranscodeJob()` supersedes the
job's plans and discards its held generations, but a FINALIZED one still waits for a
release like any other.

## The transcript output

`JobTarget::transcript()` writes `transcript.vtt`, `transcript.srt` and `transcript.json`
under its prefix (all three names are reserved there, whatever `formats` asks for). The
node transcribes through its BATCH provider, so `TranscriptOpts`'s `provider` must equal
the node's `transcription.batch_provider`; omitted, `language` follows
`transcription.language` and `formats` is all three.

```php
use AlexHackney\Tmesis\Data\Jobs\JobSource;
use AlexHackney\Tmesis\Data\Jobs\JobTarget;
use AlexHackney\Tmesis\Data\Jobs\Spec;
use AlexHackney\Tmesis\Data\Jobs\TranscriptOpts;

$job = Spec::make(JobSource::destinationRef('media', 'uploads/abc.mov'), idempotencyKey: $request->id)
    ->ladder('vod-1080p')
    ->target(
        JobTarget::hlsLadder('media', 'videos/941'),
        JobTarget::transcript('media', 'videos/941/captions'),
    )
    ->transcript(TranscriptOpts::make('deepgram', 'en', ['vtt', 'json']))
    ->callbackUrl(route('tmesis.webhooks.receive'));
```

`TranscriptOpts::keyterms()` is the optional vocabulary the batch provider is told to
favour (fighter names, the promotion, the venue, the city), the same idea as a stream's
`captions.keyterms`:

```php
$opts = TranscriptOpts::make('deepgram', 'en', ['vtt', 'json'], ['Hector Rodriguez', 'UFC', 'hector rodriguez']);

$opts->keyterms();   // ['Hector Rodriguez', 'UFC']: trimmed, the case-insensitive duplicate dropped, first spelling kept
```

- The field is optional: at most 100 terms, each 1 to 50 characters after trimming, no
  control characters. A list that breaks a rule is refused with
  `InvalidConfigurationException` naming `transcript.keyterms`.
- Omitted, `null` and `[]` all mean none.
- `keyterms()` returns the NORMALISED list (each term trimmed, case-insensitive duplicates
  removed keeping the first spelling, the order kept), and the provider is told the list
  in that order. A stream's `captions.keyterms` is instead sent as given and normalised by
  the node (`StreamRecord::captions()->keyterms()` reads back the node's list).
- **Cues are capped** (tmesis `v0.11.0`): every cue, in the transcript files and in an
  `hls_ladder` caption rendition alike, is at most 84 characters and 7 seconds. A
  provider's longer utterance is cut between words, and only a single unbreakable word
  over a bound stands alone; a re-run of the job may number its cues (`seq`) differently.
- **At acceptance, keyterms are validated up front.** An invalid list is a
  `422 validation_failed` on `transcript.keyterms`; a Deepgram batch node also refuses a
  normalised list over its conservatively estimated ~500-token cap with the same `422`,
  while a self-hosted batch node accepts a valid list and sends the whole terms up to its
  220-byte prompt bound, logging the term count and up to five omitted terms.
- **At run time, a batch HTTP `400` and a keyterms refusal by the provider in force are
  not retryable.** The list is rechecked against the provider in force: a list over that
  provider's cap, or one that no longer passes the rules, fails the `transcript` output
  with `transcribe_failed`, `retryable: false`, before any provider request, and is not
  silently trimmed to fit at that point.
- **A keyterms provider failure withholds the provider's error text.** When a provider
  refuses a request that carried keyterms, the output's error message names only the
  reason, the HTTP status and the term count, because the response text may quote a term.

## Cutting a clip (media edits)

> **Experimental in tmesis `v0.10.0`.** The shapes here are stable; the node's behaviour is
> field-gated until `v0.10.1`: the disk admission after an edit is an estimate, a whole
> re-encode of a rotation-tagged (phone) clip comes out stretched, and a keyframe boundary
> that is not an IDR frame is not proven safe to copy across. Do not depend on edits under
> disk pressure.

Since tmesis `v0.10.0` a transcoder cuts a clip out of a recording or an HLS replay:
`createMediaEdit()` builds **one** job (one clip per job) and submits it, so everything
above applies to it: status is `getTranscodeJob()`, cancel is `cancelTranscodeJob()`, the
lifecycle is the `job.*` events (progress reports a stage named `edit`), and the clip is a
`job_media_edit` generation you release like any other.

```php
use AlexHackney\Tmesis\Data\Jobs\EditSpec;
use AlexHackney\Tmesis\Data\Jobs\JobSource;
use AlexHackney\Tmesis\Data\Jobs\JobTarget;
use AlexHackney\Tmesis\Data\Jobs\MediaEditRequest;

$clip = MediaEditRequest::make(
    JobSource::prefix('vod', 'replays/941'),            // an HLS replay in the VOD bucket
    EditSpec::make()
        ->trim(120.0, 148.5)
        ->crop(656, 0, 608, 1080)                       // a 9:16 window of a 1080p frame,
        ->scale(1080, 1920)                             // then scaled: array order is run order
        ->frameAccurate(),                              // omit for a fast keyframe stream copy
    JobTarget::mediaEdit('clips', 'clips/941/highlight-1.mp4'),   // a told, complete key
    idempotencyKey: 'clip-'.$clipRecord->id,            // minted from your record, reused on retry
)->callbackUrl(route('tmesis.webhooks.receive'));

$accepted = Tmesis::node('transcode-atl-04')->transcodeJobs()->createMediaEdit($clip);
$accepted->created;   // true on 202; false on 200, the repeat of a known key (any state)
```

- **Operations.** `trim`, `concat` (up to 32 `EditRange`s, each optionally from its own
  `JobSource`), `rewrap`, `extractAudio`, `crop` and `scale`. At most one range operation
  (`trim` or `concat`) and it goes first; `crop` and `scale` run in array order; `rewrap`
  excludes `crop`, `scale` and `extractAudio`, and `extractAudio` (which keeps no frames)
  excludes `crop` and `scale`. The builder refuses these, the even-dimension rule and the
  value ranges before any request. What only the probe can decide (a range past the end of
  the source, a `crop` outside the frame) is the JOB's failure (`edit_range_out_of_source`,
  `edit_unsupported`), never a refusal at submission.
- **Container.** `mp4` by default; `mov`, `mkv`, `ts` for video, `m4a`, `mp3`, `ogg` for
  `extractAudio` (omitted follows the codec).
- **Sources.** `JobSource::prefix($destinationRef, $prefix, $rendition = null)` reads an HLS
  replay (the highest-bandwidth variant unless a `rendition` names a rung directory),
  `JobSource::destinationRef()` a file, and `JobSource::url()` only a URL that names a
  configured destination's bucket. A replay that has not been copied to the bucket yet is
  the job's `source_unreadable`, not a `404`.
- **Non-destructive.** Every output key is told by you, and no output may equal, hold or sit
  inside an input (`422 validation_failed`). Re-editing to the same key replaces the object
  only after the earlier job has finished; while it is open the key is
  `409 destination_busy`, and so is a second edit over the same replay and target from
  another worker. Retry a `409` later rather than failing the clip.
- **Where the cut landed.** `JobCompleted::edit()` (and `getTranscodeJob()->edit()`) is a
  `JobEdit`: for each kept range, the requested and actual in and out points, the output
  offset and how much was re-encoded (`reencodedGops()` 0 is a pure stream copy). A keyframe
  cut snaps to the keyframe at or before the request, so show these numbers, not the ones you
  sent.
- **On `createTranscodeJob()` too.** `Spec::edit()` takes the range operations only and lets
  the `media_edit` output sit beside `hls_ladder`, `transcript` and the rest, all reading the
  one edited file; a frame operation, `rewrap` or `extractAudio` there is refused and names
  `createMediaEdit()`. A `media_edit` output needs an `edit()`, and a `prefix` source needs
  one too.
- **Roles.** `409 role_unsupported` on an edge or a node with `jobs.enabled` off: send the
  edit to a transcoder. A presigned URL in a range source is a credential like any other:
  log `toRedactedArray()`.
- **Swept jobs.** A job that ended more than 30 days ago with every generation deleted is
  removed by the node, and `getTranscodeJob()` then throws `NotFoundException`: that is
  "gone", not an outage.

`FakeTmesis` runs an edit end to end: `completeJob($id)` reports every range landing as
asked, and `completeJob($id, edit: ['ranges' => [...]])` lets a test choose where a cut
snapped; `assertMediaEditSubmitted($key)` checks the recorded (redacted) request.

## Pausing jobs on a standalone box

On a box that is not in a fleet (tmesis `v0.9.0`, API.md 9.12a):

```php
use AlexHackney\Tmesis\Data\Jobs\JobPauseRequest;

$jobs = Tmesis::node('transcode-atl-04')->transcodeJobs();
$jobs->setTranscodePause(JobPauseRequest::make('show: fight night 12', now()->addHours(4)));
$jobs->getTranscodePause()->paused();   // exactly {paused: false} when none is active
$jobs->clearTranscodePause();           // 204, idempotent; queued jobs are claimed at once
```

A `PUT` replaces any pause in place (no second `jobs.paused`); a past `until` is stored
and reads `paused: false`. An ENROLLED box answers both writes `409 fleet_owned`
(`FleetOwnedException`, `ownedPaths()` names `jobs_pause`): its pause is the fleet's
desired state ([What each node should run](./fleet.md#what-each-node-should-run)). The same
exception now covers the stream and relay routes' `fleet_owned` (tmesis `v0.7.0`), which
earlier builds threw as a plain `ConflictException` (still its parent).
