<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Throwable;
use Turgor\LMS\Assets;
use Turgor\LMS\Read\PaperReader;
use Turgor\LMS\Read\QuestionCategories;
use Turgor\LMS\Read\QuestionSearch;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\QuestionTypes;
use Turgor\LMS\Write\QuestionWriter;

/**
 * Turgor Exam Engine -> Questions: the question bank, as a screen.
 *
 * QUESTIONS ARE ROWS, SO THEY NEED A SCREEN OF THEIR OWN. Every question lives
 * in turgee_questions, not in a post type, so WordPress draws no list for them.
 * Before this the only way to see one was to search for it from inside a quiz,
 * and there was no way at all to change one after it was written - a typo in an
 * answer key meant a wrong mark for every student until somebody edited the
 * database by hand.
 *
 * On a site moved from LearnDash, the "Questions" menu used to be LearnDash's
 * sfwd-question post list - which the exam engine never reads. Editing a
 * question there saved, looked fine, and changed nothing a student sees. This
 * screen replaces it in the menu; QuestionPostNotice says so on those posts.
 *
 * Same form as the quiz builder's composer (QuestionForm), same reader of it
 * (QuestionDraft), same writer (QuestionWriter) - one set of rules.
 */
final class QuestionBank
{
    public const SLUG = 'turgee-questions';

    public const CAPABILITY = 'edit_posts';

    private const NONCE = 'turgee_question_bank';

    private const PER_PAGE = 30;

    public static function boot(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_notices', [self::class, 'learnDashQuestionNotice']);
    }

    /**
     * On a LearnDash question post's edit screen: this is not the question
     * students are given, and here is the one that is.
     *
     * The post stays editable - LearnDash may still be active and serving it
     * - but an edit here never reaches turgee_questions, which is all the
     * exam engine reads.
     */
    public static function learnDashQuestionNotice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if ($screen === null || $screen->base !== 'post' || $screen->post_type !== Menu::LEARNDASH_QUESTIONS) {
            return;
        }

        $post = get_post();

        if ($post === null) {
            return;
        }

        global $wpdb;

        $questionId = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE question_post_id = %d',
            Tables::questions(),
            (int) $post->ID
        ));

        $link = $questionId > 0
            ? sprintf(
                ' <a href="%s">%s</a>',
                esc_url(self::editUrl($questionId)),
                esc_html__('Edit it in Turgor Exam Engine -> Questions', 'turgor-exam-engine')
            )
            : '';

        printf(
            '<div class="notice notice-warning"><p>%s%s</p></div>',
            esc_html__('This is LearnDash\'s copy of the question. Turgor Exam Engine does not read it, so changes saved here do not reach students.', 'turgor-exam-engine'),
            wp_kses_post($link)
        );
    }

    /**
     * @param array<string, scalar> $args
     */
    public static function url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('admin.php'));
    }

    public static function editUrl(int $questionId): string
    {
        return self::url(['action' => 'edit', 'question' => $questionId]);
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, self::SLUG) === false) {
            return;
        }

        Chrome::enqueue();

        $base = Assets::url();

        wp_enqueue_media();
        wp_enqueue_style('turgee-course-builder', $base . 'course-builder.css', [], Assets::version('course-builder.css'));
        wp_enqueue_script('turgee-quiz-builder', $base . 'quiz-builder.js', [], Assets::version('quiz-builder.js'), true);
        wp_localize_script('turgee-quiz-builder', 'turgeeQuizBuilder', [
            'strings' => [
                'confirmDelete' => __('Delete this question for good? It is taken off every quiz it is on.', 'turgor-exam-engine'),
            ],
        ]);
    }

    public static function render(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'turgor-exam-engine'));
        }

        $result = self::handlePost();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading which view to draw, not acting on it
        $action     = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '';
        $questionId = isset($_GET['question']) ? absint(wp_unslash($_GET['question'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($result['view'] !== null) {
            [$action, $questionId] = $result['view'];
        }

        echo '<div class="wrap tg-admin tg-question-bank">';

        $actions = Menu::helpButton('question-bank') . ' ' . sprintf(
            '<a class="button button-primary" href="%s">%s</a>',
            esc_url(self::url(['action' => 'new'])),
            esc_html__('Add question', 'turgor-exam-engine')
        );

        echo wp_kses(
            Chrome::header(
                __('Questions', 'turgor-exam-engine'),
                'flag',
                __('Every question on the site, whichever quizzes it is on. Edit one here and every quiz that uses it changes with it.', 'turgor-exam-engine'),
                $actions
            ),
            Kses::allowed()
        );

        foreach ($result['notices'] as [$kind, $message]) {
            printf(
                '<div class="notice notice-%s"><p>%s</p></div>',
                esc_attr($kind),
                esc_html($message)
            );
        }

        if ($action === 'edit' && ! QuestionWriter::canEdit($questionId)) {
            echo '<div class="notice notice-error"><p>' . esc_html__('You can only change questions you wrote. Ask an editor or administrator to change this one.', 'turgor-exam-engine') . '</p></div>';
            $action = '';
        }

        if ($action === 'new' || $action === 'edit') {
            self::renderEditor($action === 'new' ? 0 : $questionId, $result['draft']);
        } else {
            self::renderList();
        }

        echo '</div>';
    }

    /**
     * Saves or deletes, when this request is a POST from this screen.
     *
     * @return array{notices:list<array{0:string, 1:string}>, view:array{0:string, 1:int}|null, draft:array<string, mixed>|null}
     */
    public static function handlePost(): array
    {
        $none = ['notices' => [], 'view' => null, 'draft' => null];

        if (! isset($_POST['turgee_question_bank_action'])) {
            return $none;
        }

        $nonce = isset($_POST['_wpnonce']) ? sanitize_key(wp_unslash($_POST['_wpnonce'])) : '';

        if (wp_verify_nonce($nonce, self::NONCE) === false || ! current_user_can(self::CAPABILITY)) {
            return ['notices' => [['error', __('Security check failed. Reload the page and try again.', 'turgor-exam-engine')]]] + $none;
        }

        $do         = sanitize_key(wp_unslash($_POST['turgee_question_bank_action']));
        $questionId = isset($_POST['question_id']) ? absint(wp_unslash($_POST['question_id'])) : 0;

        // Every quiz shares the bank, so changing a question changes other
        // people's papers: only its author, or someone who may edit others'
        // posts, may do that.
        if ($questionId > 0 && ! QuestionWriter::canEdit($questionId)) {
            return ['notices' => [['error', __('You can only change questions you wrote. Ask an editor or administrator to change this one.', 'turgor-exam-engine')]], 'view' => ['list', 0], 'draft' => null];
        }

        if ($do === 'delete') {
            try {
                foreach (QuestionWriter::delete($questionId) as $quizId) {
                    PaperReader::forgetQuiz($quizId);
                }

                return ['notices' => [['success', __('Question deleted.', 'turgor-exam-engine')]], 'view' => ['list', 0], 'draft' => null];
            } catch (Throwable $e) {
                return ['notices' => [['error', $e->getMessage()]], 'view' => ['edit', $questionId], 'draft' => null];
            }
        }

        $raw = isset($_POST[QuestionDraft::FIELD]) && is_array($_POST[QuestionDraft::FIELD])
            ? map_deep(wp_unslash($_POST[QuestionDraft::FIELD]), 'wp_kses_post')
            : [];

        try {
            $draft = QuestionDraft::fromRequest([QuestionDraft::FIELD => $raw]);

            if ($questionId > 0) {
                QuestionWriter::update($questionId, $draft);
                $message = __('Question saved. Every quiz it is on now uses the new version.', 'turgor-exam-engine');
            } else {
                $questionId = QuestionWriter::create($draft);
                $message    = __('Question created. Add it to a quiz from that quiz\'s Questions box.', 'turgor-exam-engine');
            }

            foreach (QuestionWriter::quizzesUsing($questionId) as $quizId) {
                PaperReader::forgetQuiz($quizId);
            }

            return ['notices' => [['success', $message]], 'view' => ['edit', $questionId], 'draft' => null];
        } catch (Throwable $e) {
            // Drawn again from exactly what was posted, so fixing one box
            // does not mean typing the whole question again.
            return [
                'notices' => [['error', __('Not saved:', 'turgor-exam-engine') . ' ' . $e->getMessage()]],
                'view'    => [$questionId > 0 ? 'edit' : 'new', $questionId],
                'draft'   => $raw,
            ];
        }
    }

    private static function renderList(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters on a read-only list
        $filters = [
            'search'     => isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '',
            'category'   => isset($_GET['category']) ? intval(sanitize_text_field(wp_unslash($_GET['category']))) : 0, // -1 is "No category"
            'difficulty' => isset($_GET['difficulty']) ? sanitize_key(wp_unslash($_GET['difficulty'])) : '',
            'type'       => isset($_GET['type']) ? sanitize_text_field(wp_unslash($_GET['type'])) : '',
            'markable'   => isset($_GET['markable']) ? sanitize_key(wp_unslash($_GET['markable'])) : '',
        ];
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $result = QuestionSearch::browse($filters, $page, self::PER_PAGE);

        self::renderFilters($filters);

        printf(
            '<p class="tg-question-bank__count">%s</p>',
            esc_html(sprintf(
                /* translators: %s: number of questions */
                _n('%s question', '%s questions', $result['total'], 'turgor-exam-engine'),
                number_format_i18n($result['total'])
            ))
        );

        echo '<table class="widefat striped tg-question-bank__table"><thead><tr>';

        foreach ([
            __('Question', 'turgor-exam-engine'),
            __('Type', 'turgor-exam-engine'),
            __('Marks', 'turgor-exam-engine'),
            __('Category', 'turgor-exam-engine'),
            __('Difficulty', 'turgor-exam-engine'),
            __('Quizzes', 'turgor-exam-engine'),
        ] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }

        echo '</tr></thead><tbody>';

        if ($result['rows'] === []) {
            printf(
                '<tr><td colspan="6">%s</td></tr>',
                esc_html__('No questions match these filters.', 'turgor-exam-engine')
            );
        }

        foreach ($result['rows'] as $row) {
            $markable = QuestionTypes::isAutoGraded($row['type']);

            printf(
                '<tr><td><strong><a href="%1$s">%2$s</a></strong>%3$s'
                . '<div class="row-actions"><span>#%4$d</span> | <a href="%1$s">%5$s</a></div></td>'
                . '<td>%6$s</td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td></tr>',
                esc_url(self::editUrl($row['id'])),
                esc_html($row['title']),
                $row['snippet'] === '' || stripos($row['snippet'], rtrim($row['title'], '.…')) === 0
                    ? ''
                    : '<br><span class="description">' . esc_html($row['snippet']) . '</span>',
                (int) $row['id'],
                esc_html__('Edit', 'turgor-exam-engine'),
                $markable
                    ? esc_html(QuestionForm::shortTypeName($row['type']))
                    : '<span class="tg-builder__type is-unmarkable">' . esc_html(
                        QuestionTypes::isRealType($row['type'])
                            ? sprintf(
                                /* translators: %s: question type */
                                __('%s - cannot be marked', 'turgor-exam-engine'),
                                $row['type']
                            )
                            : __('corrupted type', 'turgor-exam-engine')
                    ) . '</span>',
                esc_html(rtrim(rtrim(number_format($row['points'], 4, '.', ''), '0'), '.')),
                esc_html($row['category'] === '' ? '—' : $row['category']),
                esc_html($row['difficulty'] === '' ? '—' : QuestionForm::difficultyName($row['difficulty'])),
                esc_html(number_format_i18n($row['quizzes']))
            );
        }

        echo '</tbody></table>';

        $pages = (int) ceil($result['total'] / self::PER_PAGE);

        if ($pages > 1) {
            $links = paginate_links([
                'base'      => add_query_arg('paged', '%#%'),
                'format'    => '',
                'current'   => $page,
                'total'     => $pages,
                'prev_text' => '&lsaquo;',
                'next_text' => '&rsaquo;',
            ]);

            if (is_string($links)) {
                echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post($links) . '</div></div>';
            }
        }
    }

    /**
     * @param array{search:string, category:int, difficulty:string, type:string, markable:string} $filters
     */
    private static function renderFilters(array $filters): void
    {
        echo '<form method="get" class="tg-question-bank__filters">';
        printf('<input type="hidden" name="page" value="%s">', esc_attr(self::SLUG));

        printf(
            '<label class="screen-reader-text" for="tg-qb-search">%1$s</label>'
            . '<input type="search" id="tg-qb-search" name="s" value="%2$s" placeholder="%1$s">',
            esc_attr__('Search title, text or ID', 'turgor-exam-engine'),
            esc_attr($filters['search'])
        );

        $categories = '<option value="0">' . esc_html__('All categories', 'turgor-exam-engine') . '</option>'
            . sprintf('<option value="-1"%s>%s</option>', selected($filters['category'], -1, false), esc_html__('No category', 'turgor-exam-engine'));

        foreach (QuestionCategories::all() as $id => $name) {
            $categories .= sprintf('<option value="%d"%s>%s</option>', $id, selected($filters['category'], $id, false), esc_html($name));
        }

        echo '<select name="category" aria-label="' . esc_attr__('Category', 'turgor-exam-engine') . '">'
            . wp_kses($categories, Kses::allowed()) . '</select>';

        $difficulties = '<option value="">' . esc_html__('Any difficulty', 'turgor-exam-engine') . '</option>'
            . sprintf('<option value="none"%s>%s</option>', selected($filters['difficulty'], 'none', false), esc_html__('Not set', 'turgor-exam-engine'));

        foreach (QuestionWriter::DIFFICULTIES as $difficulty) {
            $difficulties .= sprintf(
                '<option value="%s"%s>%s</option>',
                esc_attr($difficulty),
                selected($filters['difficulty'], $difficulty, false),
                esc_html(QuestionForm::difficultyName($difficulty))
            );
        }

        echo '<select name="difficulty" aria-label="' . esc_attr__('Difficulty', 'turgor-exam-engine') . '">'
            . wp_kses($difficulties, Kses::allowed()) . '</select>';

        $types = '<option value="">' . esc_html__('Any type', 'turgor-exam-engine') . '</option>';

        foreach (QuestionSearch::typeCounts() as $type => $count) {
            $types .= sprintf(
                '<option value="%s"%s>%s (%s)</option>',
                esc_attr($type),
                selected($filters['type'], $type, false),
                esc_html(QuestionTypes::isAutoGraded($type) ? QuestionForm::shortTypeName($type) : $type),
                esc_html(number_format_i18n($count))
            );
        }

        echo '<select name="type" aria-label="' . esc_attr__('Type', 'turgor-exam-engine') . '">'
            . wp_kses($types, Kses::allowed()) . '</select>';

        printf(
            '<select name="markable" aria-label="%s"><option value="">%s</option><option value="no"%s>%s</option><option value="yes"%s>%s</option></select>',
            esc_attr__('Can be marked', 'turgor-exam-engine'),
            esc_html__('Markable or not', 'turgor-exam-engine'),
            selected($filters['markable'], 'no', false),
            esc_html__('Cannot be marked (stops a quiz opening)', 'turgor-exam-engine'),
            selected($filters['markable'], 'yes', false),
            esc_html__('Can be marked', 'turgor-exam-engine')
        );

        printf('<button type="submit" class="button">%s</button>', esc_html__('Filter', 'turgor-exam-engine'));
        echo '</form>';
    }

    /**
     * @param array<string, mixed>|null $draft What was posted, when a save failed.
     */
    private static function renderEditor(int $questionId, ?array $draft): void
    {
        $values = null;

        if ($draft !== null) {
            $values = QuestionForm::fromRaw($draft);
        } elseif ($questionId > 0) {
            $values = QuestionForm::fromQuestion($questionId);
        } else {
            $values = QuestionForm::blank();
        }

        if ($values === null) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div><p><a href="%s">%s</a></p>',
                esc_html__('That question does not exist.', 'turgor-exam-engine'),
                esc_url(self::url()),
                esc_html__('Back to all questions', 'turgor-exam-engine')
            );

            return;
        }

        printf(
            '<p><a href="%s">&larr; %s</a></p>',
            esc_url(self::url()),
            esc_html__('All questions', 'turgor-exam-engine')
        );

        echo '<div class="tg-question-bank__editor">';

        if ($questionId > 0) {
            self::renderUsage($questionId);
        }

        echo '<form method="post" class="tg-compose tg-compose--page">';
        wp_nonce_field(self::NONCE);
        printf('<input type="hidden" name="question_id" value="%d">', (int) $questionId);

        QuestionForm::render($values);

        printf(
            '<p class="submit"><button type="submit" name="turgee_question_bank_action" value="save" class="button button-primary">%s</button></p>',
            $questionId > 0 ? esc_html__('Save question', 'turgor-exam-engine') : esc_html__('Create question', 'turgor-exam-engine')
        );

        echo '</form>';

        if ($questionId > 0) {
            echo '<form method="post" class="tg-question-bank__delete">';
            wp_nonce_field(self::NONCE);
            printf('<input type="hidden" name="question_id" value="%d">', (int) $questionId);
            printf(
                '<button type="submit" name="turgee_question_bank_action" value="delete" class="button-link button-link-delete" data-tg-confirm="%s">%s</button>',
                esc_attr__('Delete this question for good? It is taken off every quiz it is on.', 'turgor-exam-engine'),
                esc_html__('Delete question', 'turgor-exam-engine')
            );
            echo '</form>';
        }

        echo '</div>';
    }

    /**
     * Where this question is used and who has answered it - what an editor
     * needs to know before changing it.
     */
    private static function renderUsage(int $questionId): void
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT ld_question_id FROM %i WHERE id = %d',
            Tables::questions(),
            $questionId
        ));

        $quizPosts = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT z.quiz_post_id FROM %i qq
               JOIN %i z ON z.id = qq.quiz_id
              WHERE qq.question_id = %d AND z.quiz_post_id IS NOT NULL',
            Tables::quizQuestions(),
            Tables::quizzes(),
            $questionId
        )));

        $answered = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE question_id = %d',
            Tables::attemptAnswers(),
            $questionId
        ));

        echo '<div class="tg-question-bank__usage">';

        if ($quizPosts === []) {
            echo '<p>' . esc_html__('Not on any quiz yet.', 'turgor-exam-engine') . '</p>';
        } else {
            echo '<p>' . esc_html__('On these quizzes:', 'turgor-exam-engine') . '</p><ul>';

            foreach ($quizPosts as $postId) {
                $link = get_edit_post_link($postId, 'raw');

                printf(
                    '<li><a href="%s">%s</a></li>',
                    esc_url((string) $link),
                    esc_html(get_the_title($postId) !== '' ? get_the_title($postId) : '#' . $postId)
                );
            }

            echo '</ul>';
        }

        if ($answered > 0) {
            printf(
                '<p class="description">%s</p>',
                esc_html(sprintf(
                    /* translators: %s: number of recorded answers */
                    _n(
                        'Students have answered this %s time. Changing the answers changes how those past answers read; use Results -> Re-mark on a quiz to mark old attempts against a corrected key.',
                        'Students have answered this %s times. Changing the answers changes how those past answers read; use Results -> Re-mark on a quiz to mark old attempts against a corrected key.',
                        $answered,
                        'turgor-exam-engine'
                    ),
                    number_format_i18n($answered)
                ))
            );
        }

        if ($row !== null && $row->ld_question_id !== null && ImportPage::relevant()) {
            printf(
                '<p class="tg-compose__warning">%s</p>',
                esc_html__('This question came from LearnDash. Running the question import again copies LearnDash\'s version over it and undoes edits made here.', 'turgor-exam-engine')
            );
        }

        echo '</div>';
    }
}
