<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Write\CourseTree;
use Turgor\LMS\Write\QuestionWriter;
use Turgor\LMS\Write\QuizStructure;

/**
 * First-run help on the Welcome screen: a checklist that ticks itself, a
 * button that builds a small sample course, and a button that makes the pages
 * a site needs around its courses.
 *
 * ONLY EVER ADDS
 *
 * Both buttons create new posts and pages and never change or delete one
 * that exists. The sample course is marked (post meta) so a second click
 * opens the first instead of making another; the pages are remembered by id
 * so a second click skips any that are still there.
 */
final class Onboarding
{
    public const ACTION_SAMPLE = 'turgee_create_sample_course';

    public const ACTION_PAGES = 'turgee_create_standard_pages';

    public const NONCE = 'turgee_onboarding';

    public const SAMPLE_META = '_turgee_sample_course';

    public const PAGES_OPTION = 'turgee_standard_pages';

    public static function boot(): void
    {
        add_action('admin_post_' . self::ACTION_SAMPLE, [self::class, 'handleSample']);
        add_action('admin_post_' . self::ACTION_PAGES, [self::class, 'handlePages']);
    }

    // ---------------------------------------------------------------
    // The sample course
    // ---------------------------------------------------------------

    /**
     * The sample course's id, or 0 if none was made (or it was since deleted).
     */
    public static function sampleCourseId(): int
    {
        $ids = get_posts([
            'post_type'      => Types::course(),
            'post_status'    => 'any',
            'meta_key'       => self::SAMPLE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup, from an admin button
            'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'fields'         => 'ids',
            'posts_per_page' => 1,
        ]);

        return $ids === [] ? 0 : (int) $ids[0];
    }

    /**
     * Builds a course with two lessons and a three-question quiz.
     *
     * @return int The course id (the existing one if already made).
     * @throws RuntimeException If a post cannot be created.
     */
    public static function createSampleCourse(int $userId): int
    {
        $existing = self::sampleCourseId();

        if ($existing > 0) {
            return $existing;
        }

        $names  = Types::names();
        $status = user_can($userId, 'publish_posts') ? 'publish' : 'draft';

        $make = static function (string $type, string $title, string $content) use ($userId, $status): int {
            $id = wp_insert_post([
                'post_type'    => $type,
                'post_title'   => $title,
                'post_content' => $content,
                'post_status'  => $status,
                'post_author'  => $userId,
            ], true);

            if (is_wp_error($id)) {
                throw new RuntimeException(esc_html($id->get_error_message()));
            }

            return (int) $id;
        };

        $course = $make(
            $names['course'],
            __('Sample course: How plants make food', 'turgor-exam-engine'),
            '<p>' . esc_html__('A short example course. Open the course builder to see how it is put together, then change it or delete it.', 'turgor-exam-engine') . '</p>'
        );
        $lessonOne = $make(
            $names['lesson'],
            __('Photosynthesis in brief', 'turgor-exam-engine'),
            '<p>' . esc_html__('Plants use sunlight, water and carbon dioxide to make sugar and oxygen. This is called photosynthesis.', 'turgor-exam-engine') . '</p>'
        );
        $lessonTwo = $make(
            $names['lesson'],
            __('Where it happens', 'turgor-exam-engine'),
            '<p>' . esc_html__('Photosynthesis happens in the chloroplasts, which are mostly found in the leaves. Chlorophyll, the green pigment, absorbs the light.', 'turgor-exam-engine') . '</p>'
        );
        $quiz = $make($names['quiz'], __('Check what you learned', 'turgor-exam-engine'), '');

        update_post_meta($course, self::SAMPLE_META, '1');

        CourseTree::set($course, [
            ['type' => 'lesson', 'id' => $lessonOne, 'depth' => 0],
            ['type' => 'lesson', 'id' => $lessonTwo, 'depth' => 0],
            ['type' => 'quiz', 'id' => $quiz, 'depth' => 0],
        ]);

        $quizId = QuizStructure::ensureQuizForPost($quiz);

        if ($quizId > 0) {
            $questions = [];

            foreach (self::sampleQuestions() as $question) {
                $questions[] = QuestionWriter::create($question);
            }

            QuizStructure::setQuestions($quizId, $questions);
        }

        return $course;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function sampleQuestions(): array
    {
        $choice = static fn (string $text, array $answers, string $type = 'single'): array => [
            'type'    => $type,
            'title'   => '',
            'text'    => $text,
            'points'  => 1.0,
            'answers' => array_map(
                static fn (array $a): array => ['text' => $a[0], 'is_correct' => $a[1]],
                $answers
            ),
        ];

        return [
            $choice(
                __('Which gas do plants take in for photosynthesis?', 'turgor-exam-engine'),
                [
                    [__('Carbon dioxide', 'turgor-exam-engine'), true],
                    [__('Oxygen', 'turgor-exam-engine'), false],
                    [__('Nitrogen', 'turgor-exam-engine'), false],
                ]
            ),
            $choice(
                __('Photosynthesis happens in the chloroplasts.', 'turgor-exam-engine'),
                [[__('True', 'turgor-exam-engine'), true], [__('False', 'turgor-exam-engine'), false]]
            ),
            $choice(
                __('Which of these does photosynthesis need? Choose every right answer.', 'turgor-exam-engine'),
                [
                    [__('Sunlight', 'turgor-exam-engine'), true],
                    [__('Water', 'turgor-exam-engine'), true],
                    [__('Sugar', 'turgor-exam-engine'), false],
                ],
                'multiple'
            ),
        ];
    }

    // ---------------------------------------------------------------
    // The standard pages
    // ---------------------------------------------------------------

    /**
     * Slug => title and block markup.
     *
     * @return array<string, array{title:string, content:string}>
     */
    public static function pageDefinitions(): array
    {
        $block = static fn (string $name): string => '<!-- wp:turgor-exam-engine/' . $name . ' /-->';

        return [
            'courses'      => ['title' => __('Courses', 'turgor-exam-engine'), 'content' => $block('courses')],
            'sign-in'      => ['title' => __('Sign in', 'turgor-exam-engine'), 'content' => $block('login')],
            'my-account'   => ['title' => __('My account', 'turgor-exam-engine'), 'content' => $block('profile')],
            'quiz-results' => ['title' => __('My quiz results', 'turgor-exam-engine'), 'content' => $block('quiz-results')],
        ];
    }

    /**
     * The pages already made and still there, slug => page id.
     *
     * @return array<string, int>
     */
    public static function standardPages(): array
    {
        $stored = get_option(self::PAGES_OPTION, []);
        $found  = [];

        foreach (is_array($stored) ? $stored : [] as $slug => $id) {
            $post = get_post((int) $id);

            if ($post instanceof \WP_Post && $post->post_status !== 'trash') {
                $found[(string) $slug] = (int) $id;
            }
        }

        return $found;
    }

    /**
     * Makes whichever of the pages is missing.
     *
     * @return array<string, int> slug => page id, for the ones just made.
     * @throws RuntimeException If a page cannot be created.
     */
    public static function createStandardPages(int $userId): array
    {
        $have    = self::standardPages();
        $created = [];

        foreach (self::pageDefinitions() as $slug => $definition) {
            if (isset($have[$slug])) {
                continue;
            }

            $id = wp_insert_post([
                'post_type'    => 'page',
                'post_title'   => $definition['title'],
                'post_content' => $definition['content'],
                'post_status'  => user_can($userId, 'publish_pages') ? 'publish' : 'draft',
                'post_author'  => $userId,
            ], true);

            if (is_wp_error($id)) {
                throw new RuntimeException(esc_html($id->get_error_message()));
            }

            $created[$slug] = (int) $id;
        }

        update_option(self::PAGES_OPTION, $have + $created, false);

        return $created;
    }

    // ---------------------------------------------------------------
    // The checklist
    // ---------------------------------------------------------------

    /**
     * Each step with whether it is done, worked out from what exists.
     *
     * @return list<array{label:string, done:bool, url:string}>
     */
    public static function checklist(): array
    {
        $count = static function (string $type): int {
            $counts = wp_count_posts($type);

            return (int) ($counts->publish ?? 0) + (int) ($counts->draft ?? 0);
        };

        $names = Types::names();
        $pages = self::standardPages();

        return [
            [
                'label' => __('Create a course', 'turgor-exam-engine'),
                'done'  => $count($names['course']) > 0,
                'url'   => admin_url('post-new.php?post_type=' . $names['course']),
            ],
            [
                'label' => __('Add a lesson to it', 'turgor-exam-engine'),
                'done'  => $count($names['lesson']) > 0,
                'url'   => admin_url('edit.php?post_type=' . $names['course']),
            ],
            [
                'label' => __('Add a quiz', 'turgor-exam-engine'),
                'done'  => $count($names['quiz']) > 0,
                'url'   => admin_url('edit.php?post_type=' . $names['quiz']),
            ],
            [
                'label' => __('Put your courses on a page', 'turgor-exam-engine'),
                'done'  => isset($pages['courses']),
                'url'   => admin_url('admin.php?page=' . Menu::SLUG) . '#tg-onboarding-actions',
            ],
        ];
    }

    public static function render(): void
    {
        $steps  = self::checklist();
        $done   = count(array_filter($steps, static fn (array $step): bool => $step['done']));
        $sample = self::sampleCourseId();
        $pages  = self::standardPages();

        echo '<div class="tg-gs tg-onboarding">';
        echo '<h2>' . esc_html__('Quick start', 'turgor-exam-engine') . '</h2>';
        printf(
            '<p class="tg-gs__sub">%s</p>',
            esc_html(sprintf(
                /* translators: 1: steps done, 2: total steps */
                __('%1$d of %2$d done', 'turgor-exam-engine'),
                $done,
                count($steps)
            ))
        );

        echo '<ul class="tg-onboarding__list">';

        foreach ($steps as $step) {
            printf(
                '<li class="tg-onboarding__item%s"><span aria-hidden="true">%s</span> <a href="%s">%s</a></li>',
                $step['done'] ? ' tg-onboarding__item--done' : '',
                $step['done'] ? '&#10003;' : '&#9675;',
                esc_url($step['url']),
                esc_html($step['label'])
            );
        }

        echo '</ul>';

        echo '<div class="tg-onboarding__actions" id="tg-onboarding-actions">';

        if ($sample > 0) {
            printf(
                '<p><a class="button" href="%s">%s</a> <a class="button" href="%s" target="_blank" rel="noopener">%s</a></p>',
                esc_url(admin_url('post.php?post=' . $sample . '&action=edit')),
                esc_html__('Open the sample course', 'turgor-exam-engine'),
                esc_url((string) get_permalink($sample)),
                esc_html__('View it as a student', 'turgor-exam-engine')
            );
        } else {
            self::button(self::ACTION_SAMPLE, __('Create a sample course', 'turgor-exam-engine'), __('Two lessons and a three-question quiz, so you can see how it fits together.', 'turgor-exam-engine'));
        }

        if (count($pages) < count(self::pageDefinitions())) {
            self::button(self::ACTION_PAGES, __('Create the standard pages', 'turgor-exam-engine'), __('Courses, Sign in, My account and My quiz results, each using a ready-made block. Add them to your menu afterwards.', 'turgor-exam-engine'));
        } else {
            echo '<p class="description">' . esc_html__('Standard pages created. Add them to your site menu under Appearance.', 'turgor-exam-engine') . '</p>';
        }

        echo '</div></div>';
    }

    private static function button(string $action, string $label, string $help): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        printf('<input type="hidden" name="action" value="%s">', esc_attr($action));
        wp_nonce_field(self::NONCE);
        printf('<p><button type="submit" class="button button-primary">%s</button><br><span class="description">%s</span></p>', esc_html($label), esc_html($help));
        echo '</form>';
    }

    // ---------------------------------------------------------------
    // The buttons
    // ---------------------------------------------------------------

    public static function handleSample(): void
    {
        self::guard();

        try {
            $course = self::createSampleCourse(get_current_user_id());

            wp_safe_redirect(admin_url('post.php?post=' . $course . '&action=edit'));
        } catch (RuntimeException) {
            wp_safe_redirect(add_query_arg('turgee_onboarding', 'error', admin_url('admin.php?page=' . Menu::SLUG)));
        }

        exit;
    }

    public static function handlePages(): void
    {
        self::guard();

        try {
            self::createStandardPages(get_current_user_id());

            wp_safe_redirect(admin_url('edit.php?post_type=page'));
        } catch (RuntimeException) {
            wp_safe_redirect(add_query_arg('turgee_onboarding', 'error', admin_url('admin.php?page=' . Menu::SLUG)));
        }

        exit;
    }

    private static function guard(): void
    {
        $nonce = isset($_POST['_wpnonce']) ? sanitize_key(wp_unslash($_POST['_wpnonce'])) : '';

        if (wp_verify_nonce($nonce, self::NONCE) === false || ! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do that.', 'turgor-exam-engine'), '', ['response' => 403]);
        }
    }
}
