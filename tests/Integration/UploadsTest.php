<?php

declare(strict_types=1);

namespace IndianOpinion\AudioToPost\Tests\Integration;

use IndianOpinion\AudioToPost\RunState;
use IndianOpinion\AudioToPost\SourceException;
use IndianOpinion\AudioToPost\Tests\Support\AudioFixtures;
use IndianOpinion\AudioToPost\Tests\Support\WpTestCase;
use IndianOpinion\AudioToPost\WordPress\Cli;
use IndianOpinion\AudioToPost\WordPress\Uploads;

/**
 * Files the plugin puts into the Media Library itself are never left as
 * public, unattached attachments (issues 19 and 23).
 */
final class UploadsTest extends WpTestCase
{
    /** @return list<\WP_Post> */
    private function attachments(): array
    {
        return array_values(array_filter(\WPStub::$posts, static fn (\WP_Post $p): bool => $p->post_type === 'attachment'));
    }

    private function exitCode(callable $fn): int
    {
        try {
            $fn();
        } catch (\CliExit $e) {
            return $e->getCode();
        }

        return 0;
    }

    public function testCliRefusesNonAudioBeforeAnythingIsStored(): void
    {
        $dir = AudioFixtures::dir();
        $html = $dir . '/episode.html';
        file_put_contents($html, '<html><body><script>canary()</script></body></html>');
        $fake = $dir . '/episode.mp3';
        file_put_contents($fake, '<svg xmlns="http://www.w3.org/2000/svg"><script>canary()</script></svg>');
        $cli = new Cli();
        foreach ([$html, $fake] as $f) {
            \WP_CLI::$out = [];
            self::assertSame(1, $this->exitCode(static fn () => $cli->add([$f], ['rights-confirmed' => true])));
            self::assertStringContainsString('audio file', implode("\n", \WP_CLI::$out));
        }
        self::assertSame([], $this->attachments());
        self::assertDirectoryDoesNotExist($this->uploads . '/2026');
    }

    public function testCliUploadIsRemovedWhenTheRunIsRefused(): void
    {
        $f = AudioFixtures::mp3(5.0);
        $cli = new Cli();
        // No rights confirmation: the run is refused after the import.
        self::assertSame(1, $this->exitCode(static fn () => $cli->add([$f['path']], [])));
        self::assertStringContainsString('rights_not_confirmed', implode("\n", \WP_CLI::$out));
        self::assertSame([], $this->attachments());
        self::assertSame([], glob($this->uploads . '/2026/12/*') ?: []);
    }

    public function testCliUploadIsAttachedToTheRunThenToTheDraft(): void
    {
        $f = AudioFixtures::mp3(5.0);
        $cli = new Cli();
        self::assertSame(0, $this->exitCode(static fn () => $cli->add([$f['path']], ['rights-confirmed' => true, 'mode' => 'transcript'])));
        $att = $this->attachments();
        self::assertCount(1, $att);
        $runs = get_posts(['post_type' => 'audiopost_run', 'numberposts' => -1]);
        self::assertCount(1, $runs);
        $runId = $runs[0] instanceof \WP_Post ? $runs[0]->ID : (int) $runs[0];
        self::assertSame($runId, $att[0]->post_parent, 'attached to the private run, so not listed publicly');
        self::assertTrue(Uploads::ownedBy($att[0]->ID, $runId));
        $run = $this->runOf($runId);
        $this->p->runs()->confirm($runId, (string) $run->estimate?->fingerprint, false, 1);
        $this->drain();
        $run = $this->runOf($runId);
        self::assertSame(RunState::DRAFT_READY, $run->state, (string) $run->errorMessage);
        self::assertSame($run->draftIds[0], get_post($att[0]->ID)?->post_parent, 'the draft that plays it now holds it');
        // Deleting the run keeps an upload a draft uses.
        $this->p->runs()->delete($runId);
        self::assertNotNull(get_post($att[0]->ID));
    }

    public function testTranscriptUploadIsRemovedOnceImported(): void
    {
        $srt = AudioFixtures::dir() . '/t.srt';
        file_put_contents($srt, "1\n00:00:01,000 --> 00:00:03,000\nHost: Hello\n");
        $att = $this->attachment($srt, 'application/x-subrip');
        $run = $this->p->runs()->createFromUpload(['kind' => 'transcript_file', 'transcript_attachment_id' => $att], ['mode' => 'none'], 1, $att);
        self::assertSame($run->id, get_post($att)?->post_parent);
        $this->drain();
        self::assertSame(RunState::TRANSCRIPT_READY, $this->runOf($run->id)->state);
        self::assertNull(get_post($att));
        self::assertFileDoesNotExist($srt);
        self::assertContains('uploaded transcript file removed from the Media Library', $this->logLines($run->id));
        self::assertCount(1, (array) $this->p->repo()->transcript($run->id)?->segments);
    }

    public function testFailedCreateRemovesTheUpload(): void
    {
        $srt = AudioFixtures::dir() . '/t.srt';
        file_put_contents($srt, "1\n00:00:01,000 --> 00:00:03,000\nHello\n");
        $att = $this->attachment($srt, 'application/x-subrip');
        try {
            $this->p->runs()->createFromUpload(['kind' => 'transcript_file', 'transcript_attachment_id' => $att], ['mode' => 'nonsense'], 1, $att);
            self::fail('an unknown mode is refused');
        } catch (SourceException $e) {
            self::assertSame('invalid_mode', $e->errorCode());
        }
        self::assertNull(get_post($att));
        self::assertFileDoesNotExist($srt);
    }

    public function testRunDeleteRemovesAnUnusedUploadButNotAPickedAttachment(): void
    {
        $up = $this->attachment(AudioFixtures::mp3(5.0)['path']);
        $run = $this->p->runs()->createFromUpload(['kind' => 'attachment', 'attachment_id' => $up], ['rights_confirmed' => true], 1, $up);
        $picked = $this->attachment(AudioFixtures::mp3(6.0)['path']);
        $other = $this->p->runs()->create(['kind' => 'attachment', 'attachment_id' => $picked], ['rights_confirmed' => true], 1);
        $this->p->runs()->delete($run->id);
        $this->p->runs()->delete($other->id);
        self::assertNull(get_post($up));
        self::assertNotNull(get_post($picked), 'an attachment the editor picked is never removed');
        self::assertSame(0, get_post($picked)?->post_parent);
    }
}
