<?php

declare(strict_types=1);

namespace IndianOpinion\AudioToPost\WordPress;

use IndianOpinion\AudioToPost\Audio\FormatDetector;

/**
 * Files the plugin itself put into the Media Library: an audio file or a
 * transcript uploaded on the New run screen, or a local file given to
 * `wp audio-to-post add`.
 *
 * WordPress treats an unattached attachment as public: anyone can list it
 * through the REST media collection. So an upload is attached to its run
 * (a private post) as soon as the run exists, which hides it from that
 * listing, and it is removed when nothing needs it any more:
 *
 * - a transcript upload once it has been parsed into the run;
 * - any upload when the run could not be created;
 * - an audio upload still attached to its run when the run is deleted.
 *
 * An audio upload that a draft uses for its audio block is attached to
 * that draft instead, so it becomes public when the draft is published,
 * like any other media in a post.
 *
 * Attachments an editor picked from the Media Library are never touched.
 */
final class Uploads
{
    /** Post meta on the attachment: the id of the run that owns it. */
    public const META = '_audiopost_upload_run';

    /** Extensions accepted for an audio file the plugin imports itself. */
    public const AUDIO_EXTENSIONS = ['mp3', 'm4a', 'wav', 'ogg', 'oga', 'flac'];

    /**
     * Why a local file cannot be imported as audio, or null when it can.
     * The extension must be an audio one that WordPress maps to an audio
     * type, and the first bytes must be a supported audio format, so a
     * page or script under an audio name is refused too.
     */
    public static function audioProblem(string $name, string $path): ?string
    {
        $message = 'Give an audio file (MP3, WAV, M4A, Ogg or FLAC).';
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, self::AUDIO_EXTENSIONS, true)) {
            return $message;
        }
        $type = wp_check_filetype($name);
        $mime = is_string($type['type'] ?? null) ? $type['type'] : '';
        if (!str_starts_with($mime, 'audio/') && $mime !== 'application/ogg') {
            return $message;
        }
        $fh = is_file($path) ? fopen($path, 'rb') : false;
        if ($fh === false) {
            return 'The file cannot be read.';
        }
        $head = (string) fread($fh, 4096);
        fclose($fh);
        if (!in_array(FormatDetector::sniff($head), FormatDetector::AUDIO_FORMATS, true)) {
            return 'The file does not look like audio: ' . $message;
        }

        return null;
    }

    /** Attach a fresh upload to the run it was made for. */
    public static function claim(int $attachmentId, int $runId): void
    {
        if ($attachmentId <= 0 || $runId <= 0) {
            return;
        }
        update_post_meta($attachmentId, self::META, $runId);
        wp_update_post(['ID' => $attachmentId, 'post_parent' => $runId]);
    }

    /** Remove an upload whose run was never created. */
    public static function discard(int $attachmentId): void
    {
        if ($attachmentId > 0) {
            wp_delete_attachment($attachmentId, true);
        }
    }

    /** True when the attachment is a plugin upload owned by this run. */
    public static function ownedBy(int $attachmentId, int $runId): bool
    {
        if ($attachmentId <= 0 || $runId <= 0) {
            return false;
        }
        $post = get_post($attachmentId);

        return $post instanceof \WP_Post && $post->post_type === 'attachment'
            && (int) get_post_meta($attachmentId, self::META, true) === $runId;
    }

    /**
     * Remove a plugin upload the run no longer needs. Returns true when
     * it was removed.
     */
    public static function consume(int $attachmentId, int $runId): bool
    {
        if (!self::ownedBy($attachmentId, $runId)) {
            return false;
        }
        wp_delete_attachment($attachmentId, true);

        return true;
    }

    /**
     * A draft uses the upload for its audio block: attach it to the draft,
     * so it is listed exactly when the draft is. Only the first draft
     * takes it; later drafts link the same file.
     */
    public static function handToDraft(int $attachmentId, int $runId, int $postId): void
    {
        if (!self::ownedBy($attachmentId, $runId)) {
            return;
        }
        $post = get_post($attachmentId);
        if ($post instanceof \WP_Post && (int) $post->post_parent === $runId) {
            wp_update_post(['ID' => $attachmentId, 'post_parent' => $postId]);
        }
    }

    /**
     * The run is being deleted: remove its upload when no draft took it.
     * WordPress would otherwise detach it and make it public again.
     */
    public static function release(int $attachmentId, int $runId): bool
    {
        if (!self::ownedBy($attachmentId, $runId)) {
            return false;
        }
        $post = get_post($attachmentId);
        if (!$post instanceof \WP_Post || (int) $post->post_parent !== $runId) {
            return false;
        }
        wp_delete_attachment($attachmentId, true);

        return true;
    }
}
