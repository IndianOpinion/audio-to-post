<?php

declare(strict_types=1);

namespace IndianOpinion\AudioToPost\Tests\Integration;

use IndianOpinion\AudioToPost\Tests\Support\WpTestCase;
use IndianOpinion\AudioToPost\WordPress\RunRepository;

/**
 * The run type must not fall back to ordinary post capabilities, or core
 * surfaces (XML-RPC, bulk trash, quick edit) let an editor act on other
 * users' runs (issue 18).
 */
final class RunCapabilitiesTest extends WpTestCase
{
    /** The capabilities a default WordPress editor holds that matter here. */
    private const EDITOR = ['read', 'upload_files', 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts', 'moderate_comments', 'manage_categories', 'unfiltered_html'];

    /**
     * The primitives core's map_meta_cap() consults for edit_post,
     * delete_post, read_post and publish_post, and for creating a post.
     */
    private const CONSULTED = ['edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts', 'create_posts'];

    public function testEveryWriteCapabilityIsTheManageCapability(): void
    {
        RunRepository::registerPostType();
        $args = \WPStub::$postTypes[RunRepository::POST_TYPE];
        self::assertTrue($args['map_meta_cap'] ?? false);
        self::assertSame(['audiopost_run', 'audiopost_runs'], $args['capability_type'] ?? null);
        $caps = $args['capabilities'] ?? [];
        foreach (self::CONSULTED as $primitive) {
            self::assertSame('manage_options', $caps[$primitive] ?? null, $primitive);
            self::assertNotContains($caps[$primitive], self::EDITOR, $primitive . ' must not be something an editor holds');
        }
        self::assertFalse($args['show_ui']);
        self::assertFalse($args['show_in_rest']);
    }

    public function testFilteredManageCapabilityIsUsed(): void
    {
        add_filter('audiopost_capability_manage', static fn (): string => 'audiopost_manage');
        RunRepository::registerPostType();
        $caps = \WPStub::$postTypes[RunRepository::POST_TYPE]['capabilities'];
        foreach (self::CONSULTED as $primitive) {
            self::assertSame('audiopost_manage', $caps[$primitive]);
        }
    }
}
