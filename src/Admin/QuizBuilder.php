<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Throwable;
use Turgor\LMS\Assets;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\PaperReader;
use Turgor\LMS\Read\QuestionCategories;
use Turgor\LMS\Read\QuestionSearch;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Score\QuestionTypes;
use Turgor\LMS\Write\QuestionWriter;
use Turgor\LMS\Write\QuizSettings;
use Turgor\LMS\Write\QuizStructure;
use WP_Post;

/**
 * The quiz builder: which questions a quiz asks, and in what order.
 *
 * THE SAME FORM AS THE COURSE BUILDER, WITH ONE PART IT CANNOT SHARE
 *
 * Saved with the post, hidden inputs carrying the order, drag to reorder. All
 * of that is CourseBuilder's shape and for the same reasons.
 *
 * What cannot be shared is the picker. There are 194 lessons and a <select>
 * renders them instantly; there are 26,937 questions and it does not. So this
 * one searches, over admin-ajax, and that is the only asynchronous thing here -
 * finding a question is a read, and a read that fails leaves nothing damaged.
 * The save is still a form post.
 *
 * IT SHOWS WHETHER A QUESTION CAN BE MARKED
 *
 * QuestionTypes::AUTO_GRADED is four types: single, multiple, cloze_answer
 * and free_answer. The site also holds sort_answer and matrix_sort_answer,
 * which this engine cannot mark, and 54 questions whose `type` column is not a type
 * at all but a fragment of an answer that LearnDash stored wrong years ago.
 *
 * A quiz carrying one of those is refused to students rather than sat, because
 * the alternative is handing somebody a zero on a question nobody marked. That
 * is the right behaviour and it is invisible from the editor - a quiz that
 * simply will not open, with nothing on the screen saying why. So the builder
 * says it here, on the row, at the moment somebody is choosing.
 *
 * QUESTIONS ARE ROWS, NOT POSTS
 *
 * Same rule as everywhere in src/: no wp_insert_post, no update_post_meta,
 * enforced by a static test. Questions live in turgee_questions - imported
 * from LearnDash, or written here with the composer
 * (QuestionWriter) - and this arranges them.
 */
final class QuizBuilder
{

    public const NONCE = 'turgee_quiz_builder';

    public const FIELD = 'turgee_quiz_questions';

    public const SEARCH_ACTION = 'turgee_quiz_search_questions';


    /** Where a save's complaints wait for the redirect that shows them. */
    public const NOTICE = 'turgee_quiz_builder_notice_';

    public static function boot(): void
    {
        // Generic hooks: the quiz type is known only once Content\Types has
        // decided, after this boots.
        add_action('add_meta_boxes', [self::class, 'addMetaBox']);
        add_action('save_post', [self::class, 'save'], 10, 2);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_ajax_' . self::SEARCH_ACTION, [self::class, 'handleSearch']);
        add_action('admin_notices', [self::class, 'notice']);
    }

    public static function addMetaBox(string $postType = ''): void
    {
        if ($postType !== '' && $postType !== Types::quiz()) {
            return;
        }

        add_meta_box(
            'turgee-quiz-builder',
            __('Questions', 'turgor-exam-engine'),
            [self::class, 'render'],
            Types::quiz(),
            'normal',
            'high'
        );
    }

    public static function enqueue(string $hook): void
    {
        if (! in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }

        if (get_post_type() !== Types::quiz()) {
            return;
        }

        $base = Assets::url();

        // For the composer's "Add image" button - see mediaButton().
        wp_enqueue_media();

        wp_enqueue_style('turgee-course-builder', $base . 'course-builder.css', [], Assets::version('course-builder.css'));
        wp_enqueue_script('turgee-quiz-builder', $base . 'quiz-builder.js', [], Assets::version('quiz-builder.js'), true);
        CourseBuilder::enqueuePaneOpener();

        wp_localize_script('turgee-quiz-builder', 'turgeeQuizBuilder', [
            'ajaxUrl'  => admin_url('admin-ajax.php'),
            'action'   => self::SEARCH_ACTION,

            // A nonce of its OWN, not the save nonce. The search is a
            // different capability question from the write, and reusing one
            // token for both means a leak of the read token is a write token.
            'nonce'    => wp_create_nonce(self::SEARCH_ACTION),
            'strings'  => [
                'searching' => __('Searching…', 'turgor-exam-engine'),
                'none'      => __('No questions match that.', 'turgor-exam-engine'),
                'failed'    => __('Search failed. Please try again.', 'turgor-exam-engine'),
                'add'       => __('Add', 'turgor-exam-engine'),
                'remove'    => __('Remove', 'turgor-exam-engine'),
                'short'     => __('Type at least two characters.', 'turgor-exam-engine'),
            ],
        ]);
    }

    public static function render(WP_Post $post): void
    {
        $quizId = QuizStructure::quizIdForPost((int) $post->ID);

        wp_nonce_field(self::NONCE, self::NONCE);

        echo '<div class="tg-builder">';

        // A QUIZ LEARNDASH OWNS BUT NOBODY HAS IMPORTED is the only case that
        // gets refused here, and it has to be: writing rows for it now would
        // put a native turgee_quizzes row on the same quiz_post_id the importer
        // will later upsert against, and that import would then report failure
        // on a quiz that had in fact arrived.
        //
        // This used to refuse EVERY quiz without an imported row, which meant
        // a quiz somebody had just created - one LearnDash has never heard of
        // and never will - could not be edited at all. The composer was
        // unreachable in exactly the case it exists for.
        if ($quizId <= 0 && QuizStructure::belongsToLearnDash((int) $post->ID)) {
            echo '<p class="tg-builder__empty">'
                . esc_html__(
                    'This quiz came from LearnDash and has not been imported yet, so its questions cannot be edited here. Run the quiz import first.',
                    'turgor-exam-engine'
                )
                . '</p></div>';

            return;
        }

        if ($quizId <= 0) {
            // Nothing is written until the editor presses Update, so the
            // screen says what pressing it will do rather than creating a row
            // because somebody opened a page.
            printf(
                '<p class="tg-builder__note">%s</p>',
                esc_html__(
                    'This is a new quiz. It will be set up for the quiz engine when you update it.',
                    'turgor-exam-engine'
                )
            );
        } else {
            // Settings need a real turgee_quizzes row to attach the
            // uses_default_* flags to - a quiz that does not exist yet has
            // nothing for this section to read or write, same reason the
            // questions list below is empty for a new quiz too.
            self::renderSettings($quizId);
        }

        $chosen    = $quizId > 0 ? QuizStructure::questionIds($quizId) : [];
        $questions = self::decorate(QuestionSearch::byIds($chosen));

        // THE LIST IS ALWAYS POSTED, EVEN WHEN IT IS EMPTY. A browser sends
        // no key at all for zero inputs, so without this a brand-new quiz -
        // or one whose last question was just removed - posts exactly what
        // Quick Edit does, and save() leaves it alone: the new quiz's
        // composer question was discarded, and the last
        // question could never be removed. 0 is not a question id;
        // CourseStructure::clean() drops it. Outside the <ol>, so the
        // script's rows never touch it.
        printf('<input type="hidden" name="%s[]" value="0">', esc_attr(self::FIELD));

        echo '<ol class="tg-builder__steps" data-tg-builder-steps>';

        foreach ($questions as $question) {
            echo wp_kses(self::row($question), Kses::allowed());
        }

        echo '</ol>';

        printf(
            '<p class="tg-builder__empty"%s>%s</p>',
            $questions === [] ? '' : ' hidden',
            esc_html__('No questions yet. Search below to add one.', 'turgor-exam-engine')
        );

        self::renderSearch();
        self::renderComposer();

        echo '</div>';
    }

    /**
     * The four settings with real backing (time limit, passing score,
     * retake limit, question pagination) - global defaults live on their
     * own "Quiz Settings" page under the LMS menu; this is where ONE quiz
     * overrides them, or opts into following whatever the site default is.
     *
     * See the design notes, 2026-08-27-quiz-settings-design.md.
     */
    private static function renderSettings(int $quizId): void
    {
        $own      = QuizSettings::ownValues($quizId);
        $defaults = QuizSettings::defaults();

        echo '<fieldset class="tg-quiz-settings"><legend>'
            . esc_html__('Quiz settings', 'turgor-exam-engine') . '</legend>';

        self::settingRow(
            'time_limit',
            __('Time limit (seconds)', 'turgor-exam-engine'),
            $own['time_limit'],
            $own['uses_default_time_limit'],
            $defaults['time_limit'] === null ? __('untimed', 'turgor-exam-engine') : $defaults['time_limit']
        );

        self::settingRow(
            'passing_percent',
            __('Passing score (%)', 'turgor-exam-engine'),
            $own['passing_percent'],
            $own['uses_default_passing_percent'],
            $defaults['passing_percent'] === null
                ? __('any submitted attempt passes', 'turgor-exam-engine')
                : $defaults['passing_percent']
        );

        self::settingRow(
            'max_attempts',
            __('Retake limit', 'turgor-exam-engine'),
            $own['max_attempts'],
            $own['uses_default_max_attempts'],
            $defaults['max_attempts'] === null ? __('unlimited', 'turgor-exam-engine') : $defaults['max_attempts']
        );

        self::settingRow(
            'questions_per_page',
            __('Questions per page', 'turgor-exam-engine'),
            $own['questions_per_page'],
            $own['uses_default_questions_per_page'],
            $defaults['questions_per_page']
        );

        self::renderShuffleRow($quizId);
        self::renderNegativeMarkingRow($quizId);
        self::renderOpenToAllRow($quizId);

        echo '</fieldset>';
    }

    /**
     * Question/answer order, shuffled per attempt rather than fixed. No
     * "use site default" here, unlike the four settings above - a shuffle
     * is naturally a per-quiz yes/no with an off default, the same shape
     * WpProQuiz's own quiz settings screen gave it, not a value with a
     * site-wide fallback worth inheriting.
     *
     * Writes turgee_quizzes.randomize_questions/randomize_answers directly,
     * bypassing QuizSettings entirely - see PaperReader::shuffled() for
     * where these are actually read.
     */
    private static function renderShuffleRow(int $quizId): void
    {
        $randomization = QuizStructure::randomization($quizId);

        printf(
            '<p class="tg-quiz-settings__row"><label><input type="checkbox" name="turgee_quiz_randomize_questions" '
                . 'value="1" %s> %s</label></p>',
            checked($randomization['questions'], true, false),
            esc_html__('Shuffle question order for each attempt', 'turgor-exam-engine')
        );

        printf(
            '<p class="tg-quiz-settings__row"><label><input type="checkbox" name="turgee_quiz_randomize_answers" '
                . 'value="1" %s> %s</label></p>',
            checked($randomization['answers'], true, false),
            esc_html__('Shuffle answer order for each attempt', 'turgor-exam-engine')
        );
    }

    /**
     * Negative marking for this quiz: on/off, and the share of a question's
     * marks a wrong answer costs when the question sets no penalty of its
     * own. A question's own "Negative marks" value always wins.
     */
    private static function renderOpenToAllRow(int $quizId): void
    {
        printf(
            '<p class="tg-quiz-settings__row"><label><input type="checkbox" name="turgee_quiz_open_to_all" '
                . 'value="1" %s> %s</label><br><span class="description">%s</span></p>',
            checked(QuizStructure::openToAll($quizId), true, false),
            esc_html__('Open to every signed-in student', 'turgor-exam-engine'),
            esc_html__('For a standalone mock test: anyone signed in can take it from its own page, without a course or an enrolment. Leave off for a quiz that should only open inside its course.', 'turgor-exam-engine')
        );
    }

    private static function renderNegativeMarkingRow(int $quizId): void
    {
        $negative = QuizStructure::negativeMarking($quizId);
        $percent  = round($negative['rate'] * 100, 2);

        printf(
            '<p class="tg-quiz-settings__row"><label><input type="checkbox" name="turgee_quiz_negative_marking" '
                . 'value="1" %s> %s</label></p>',
            checked($negative['enabled'], true, false),
            esc_html__('Negative marking: deduct marks for wrong answers', 'turgor-exam-engine')
        );

        printf(
            '<p class="tg-quiz-settings__row"><label for="turgee-quiz-negative-rate">%s</label> '
                . '<input type="number" id="turgee-quiz-negative-rate" name="turgee_quiz_negative_rate" value="%s" min="0" max="100" step="0.01" class="small-text"> %%'
                . '<br><span class="description">%s</span></p>',
            esc_html__('Deduct', 'turgor-exam-engine'),
            esc_attr((string) $percent),
            esc_html__('of a question\'s marks for each wrong answer, when the question has no negative marks of its own (for example 25 for a +4 / -1 paper). Unanswered questions are never penalised.', 'turgor-exam-engine')
        );
    }

    /**
     * ONE ROW, EDITABLE VALUE NEXT TO ITS OWN OVERRIDE CHECKBOX
     *
     * The value field stays enabled even while the checkbox is ticked -
     * disabling it would stop it posting at all, and the design's own
     * "unlosable" rule needs the quiz's stored value to survive a save made
     * while the box is ticked, not just while it happens to be unticked.
     * quiz-builder.js dims it for clarity; save() is what actually decides
     * whether the posted value gets written, from the checkbox alone.
     */
    private static function settingRow(string $setting, string $label, ?string $value, bool $usesDefault, string $defaultDisplay): void
    {
        printf(
            '<p class="tg-quiz-settings__row" data-tg-setting-row>'
            . '<label>%s <input type="number" step="any" name="turgee_quiz_settings[%s]" value="%s" data-tg-setting-value></label> '
            . '<label class="tg-quiz-settings__default">'
            . '<input type="checkbox" name="turgee_quiz_settings_use_default[%s]" value="1" %s data-tg-setting-default> %s'
            . '</label></p>',
            esc_html($label),
            esc_attr($setting),
            esc_attr((string) $value),
            esc_attr($setting),
            checked($usesDefault, true, false),
            esc_html(sprintf(
                /* translators: %s: the site's current default value or description */
                __('Use site default (currently: %s)', 'turgor-exam-engine'),
                $defaultDisplay
            ))
        );
    }

    private static function renderSearch(): void
    {
        printf(
            '<div class="tg-builder__add">'
            . '<label class="screen-reader-text" for="tg-quiz-search">%s</label>'
            . '<input type="search" id="tg-quiz-search" class="regular-text" '
            . 'placeholder="%s" data-tg-quiz-search autocomplete="off">'
            . '</div>'
            . '<div class="tg-builder__results" data-tg-quiz-results aria-live="polite"></div>',
            esc_html__('Search questions', 'turgor-exam-engine'),
            esc_attr__('Search questions by title or text…', 'turgor-exam-engine')
        );
    }

    /**
     * The form that writes a question that never existed before.
     *
     * SAVED WITH THE QUIZ, like everything else in these builders. No AJAX,
     * one Update button, and the question and its placement on the paper land
     * in the same request - so there is no state where the question exists and
     * the quiz does not know about it.
     *
     * IT IS A <details>, CLOSED BY DEFAULT
     *
     * Most visits to this screen are to reorder a paper, not to write a
     * question, and an eight-field form open above the paper makes the common
     * job harder. Closed, it is one line; open, it is the whole composer. It
     * posts either way - a <details> element hides its contents, it does not
     * remove them from the form - which is exactly why present() has to be the
     * thing that decides whether anybody used it.
     */
    private static function renderComposer(): void
    {
        printf(
            '<details class="tg-compose"><summary class="tg-compose__open">%s</summary>',
            esc_html__('Write a new question', 'turgor-exam-engine')
        );

        // SAID BEFORE THEY TYPE, not after. A question created here has no
        // LearnDash original, and QuizImporter::placeQuestions clears the
        // paper and re-places only questions that have one.
        // Only where there is a LearnDash import to re-run.
        if (ImportPage::relevant()) {
            printf(
                '<p class="tg-compose__warning">%s</p>',
                esc_html__(
                    'Questions written here belong to this site, not to LearnDash - re-running the quiz import rebuilds only what LearnDash supplies and leaves this one where it is, at the end of the paper.',
                    'turgor-exam-engine'
                )
            );
        }

        self::field(
            'text',
            __('Question', 'turgor-exam-engine'),
            '<textarea id="tg-q-text" name="' . esc_attr(QuestionDraft::FIELD) . '[text]" rows="4" '
                . 'class="large-text" placeholder="'
                . esc_attr__('What is being asked?', 'turgor-exam-engine') . '"></textarea>'
                . self::mediaButton('tg-q-text'),
            __('Basic HTML is kept, so superscripts and formulae survive.', 'turgor-exam-engine')
        );

        self::renderTypeAndPoints();
        self::renderClassification();
        self::renderTemplate();
        self::renderAnswers();

        self::field(
            'title',
            __('Title', 'turgor-exam-engine'),
            '<input type="text" id="tg-q-title" name="' . esc_attr(QuestionDraft::FIELD) . '[title]" '
                . 'class="regular-text">',
            __('Only for finding it later. Left blank, the question itself is used.', 'turgor-exam-engine')
        );

        self::field(
            'explanation',
            __('Explanation', 'turgor-exam-engine'),
            '<textarea id="tg-q-explanation" name="' . esc_attr(QuestionDraft::FIELD)
                . '[explanation]" rows="2" class="large-text"></textarea>'
                . self::mediaButton('tg-q-explanation'),
            __('Shown after the quiz is submitted. Optional.', 'turgor-exam-engine')
        );

        self::renderSecondLanguage();

        printf(
            '<p class="tg-compose__note">%s</p>',
            esc_html__(
                'The question is created when you update the quiz, and goes to the end of the paper.',
                'turgor-exam-engine'
            )
        );

        echo '</details>';
    }

    /**
     * The question in a second language - for example Hindi for SSC, IBPS
     * and UPSC papers. Exam Mode in Pro shows a "View in" switch when a
     * question has one; scoring is per question, so nothing else changes.
     * Folded away, because most questions on most sites have no
     * translation. Opening it also shows a second box on each answer row.
     */
    private static function renderSecondLanguage(): void
    {
        $field = esc_attr(QuestionDraft::FIELD);

        printf(
            '<details class="tg-compose__alt"><summary>%s</summary><p class="description">%s</p>',
            esc_html__('Second language (optional)', 'turgor-exam-engine'),
            esc_html__('The same question in another language, such as Hindi. Students can switch between the two on the exam screen. Each answer row now has a second box for its translation.', 'turgor-exam-engine')
        );

        self::field(
            'text-alt',
            __('Question, second language', 'turgor-exam-engine'),
            '<textarea id="tg-q-text-alt" name="' . $field . '[text_alt]" rows="3" class="large-text" lang=""></textarea>',
            ''
        );

        self::field(
            'explanation-alt',
            __('Explanation, second language', 'turgor-exam-engine'),
            '<textarea id="tg-q-explanation-alt" name="' . $field . '[explanation_alt]" rows="2" class="large-text"></textarea>',
            ''
        );

        echo '</details>';
    }

    /**
     * Type and marks, which decide how the thing is scored.
     */
    private static function renderTypeAndPoints(): void
    {
        $field = esc_attr(QuestionDraft::FIELD);

        $options = '';

        foreach (QuestionWriter::CREATABLE as $type) {
            $options .= sprintf(
                '<option value="%s">%s</option>',
                esc_attr($type),
                esc_html(self::typeName($type))
            );
        }

        echo '<div class="tg-compose__row">';

        self::field(
            'type',
            __('Type', 'turgor-exam-engine'),
            '<select id="tg-q-type" name="' . $field . '[type]" data-tg-q-type>' . $options . '</select>',
            // Four types this engine can mark itself - see
            // QuestionWriter::CREATABLE for why the others are not here.
            __('Only types this engine can mark by itself.', 'turgor-exam-engine')
        );

        self::field(
            'points',
            __('Marks', 'turgor-exam-engine'),
            '<input type="number" id="tg-q-points" name="' . $field . '[points]" '
                . 'value="1" min="0.0001" step="any" class="small-text">',
            ''
        );

        self::field(
            'partial',
            __('Partial marks', 'turgor-exam-engine'),
            '<label><input type="checkbox" id="tg-q-partial" name="' . $field . '[partial_marking]" value="1"> '
                . esc_html__('Partly right earns a share', 'turgor-exam-engine') . '</label>',
            __('Multiple-answer questions in Exam Mode only (JEE Advanced style): picking some of the correct options and no wrong one earns that share of the marks. Off: only the exact set scores.', 'turgor-exam-engine')
        );

        self::field(
            'negative',
            __('Negative marks', 'turgor-exam-engine'),
            '<input type="number" id="tg-q-negative" name="' . $field . '[negative_points]" '
                . 'value="" min="0" step="any" class="small-text" placeholder="' . esc_attr__('quiz default', 'turgor-exam-engine') . '">',
            // The sign is fixed in QuestionDraft, because a typed "-1" here
            // would otherwise ADD a mark for a wrong answer.
            __('Leave blank to use the quiz\'s rate. A number here (0 included) replaces it for this question, subtracted when wrong - while Negative marking is on in the quiz\'s settings.', 'turgor-exam-engine')
        );

        echo '</div>';
    }

    /**
     * How this question is classified - not what it asks or how it is
     * marked, which is everything above and below this. Both optional:
     * a blank category or difficulty is "not classified", not a default
     * value, matching QuestionWriter's own treatment of both.
     *
     * CATEGORY IS A NAME AN EDITOR TYPES, NOT AN ID THEY LOOK UP. A <select>
     * of existing categories would need this screen to know the whole list
     * up front and would have nowhere to type a new one; a <datalist> gives
     * the same "reuse what already exists" behaviour as a type-ahead while
     * still accepting anything not already on the list. See
     * QuestionCategoryWriter for the get-or-create this feeds.
     */
    private static function renderClassification(): void
    {
        $field = esc_attr(QuestionDraft::FIELD);

        $datalist = '';

        foreach (QuestionCategories::all() as $name) {
            $datalist .= sprintf('<option value="%s">', esc_attr($name));
        }

        $difficultyOptions = '<option value="">' . esc_html__('Not set', 'turgor-exam-engine') . '</option>';

        foreach (QuestionWriter::DIFFICULTIES as $difficulty) {
            $difficultyOptions .= sprintf(
                '<option value="%s">%s</option>',
                esc_attr($difficulty),
                esc_html(self::difficultyName($difficulty))
            );
        }

        echo '<div class="tg-compose__row">';

        self::field(
            'category',
            __('Category', 'turgor-exam-engine'),
            '<input type="text" id="tg-q-category" name="' . $field . '[category]" '
                . 'class="regular-text" list="tg-q-category-list">'
                . '<datalist id="tg-q-category-list">' . $datalist . '</datalist>',
            __('Optional. Type an existing one to reuse it, or a new name to create it.', 'turgor-exam-engine')
        );

        self::field(
            'difficulty',
            __('Difficulty', 'turgor-exam-engine'),
            '<select id="tg-q-difficulty" name="' . $field . '[difficulty]">' . $difficultyOptions . '</select>',
            ''
        );

        echo '</div>';
    }

    private static function difficultyName(string $difficulty): string
    {
        switch ($difficulty) {
            case 'medium':
                return __('Medium', 'turgor-exam-engine');
            case 'hard':
                return __('Hard', 'turgor-exam-engine');
            default:
                return __('Easy', 'turgor-exam-engine');
        }
    }

    /**
     * The sentence a fill-in-the-blank question is made of.
     *
     * ONE FIELD, NOT A LIST OF GAPS. WpProQuiz stores a cloze question as the
     * whole sentence with the answers written into it in braces, and the
     * grader reads it back the same way - so a form offering "gap 1, gap 2"
     * boxes would have to reassemble that syntax and would then disagree with
     * LearnDash about the edges of it.
     *
     * Hidden until the type is set to fill-in-the-blank. It still posts while
     * hidden, which is why the writer only looks at it for that type.
     */
    private static function renderTemplate(): void
    {
        printf(
            '<div class="tg-compose__cloze" data-tg-cloze hidden>'
            . '<p class="tg-compose__field"><label for="tg-q-template">%s</label>'
            . '<textarea id="tg-q-template" name="%s[template]" rows="3" class="large-text" '
            . 'placeholder="%s"></textarea>'
            . '<span class="description">%s</span></p></div>',
            esc_html__('Sentence with gaps', 'turgor-exam-engine'),
            esc_attr(QuestionDraft::FIELD),
            esc_attr__('The powerhouse of the cell is the {mitochondrion}.', 'turgor-exam-engine'),
            esc_html__(
                'Put each answer in braces. {one|3} is worth 3 marks; {[one][two]} accepts either. Matching ignores case, and every gap must be right.',
                'turgor-exam-engine'
            )
        );
    }

    /**
     * The answers, and which of them are right.
     */
    private static function renderAnswers(): void
    {
        printf(
            '<fieldset class="tg-compose__answers" data-tg-choice><legend>%s</legend>',
            esc_html__('Answers', 'turgor-exam-engine')
        );

        printf(
            '<p class="description">%s</p>',
            esc_html__('Tick every answer that is correct. Blank rows are ignored.', 'turgor-exam-engine')
        );

        echo '<ol class="tg-compose__list" data-tg-answers>';

        // FOUR, because that is what a multiple-choice question on this site
        // has, and an editor should not have to press "add" before they can
        // start typing. Blank ones are dropped by QuestionDraft.
        for ($i = 0; $i < 4; $i++) {
            echo wp_kses(self::answerRow($i), Kses::allowed());
        }

        echo '</ol>';

        printf(
            '<button type="button" class="button" data-tg-add-answer>%s</button>',
            esc_html__('Add another answer', 'turgor-exam-engine')
        );

        echo '</fieldset>';
    }

    public static function answerRow(int $index): string
    {
        return sprintf(
            '<li class="tg-compose__answer" data-tg-answer>'
            . '<label class="tg-compose__correct">'
            . '<input type="checkbox" name="%1$s[answers][%2$d][correct]" value="1" data-tg-correct>'
            . '<span class="screen-reader-text">%3$s</span></label>'
            . '<input type="text" class="large-text" name="%1$s[answers][%2$d][text]" '
            . 'placeholder="%4$s">'
            // No target id, unlike mediaButton(): "Add another answer" clones
            // this row, so quiz-builder.js finds the [text] box in the row
            // the button sits in instead.
            . '<button type="button" class="button tg-compose__media" data-tg-insert-media-answer>%6$s</button>'
            . '<input type="text" class="large-text tg-compose__alt-input" name="%1$s[answers][%2$d][text_alt]" '
            . 'placeholder="%5$s">'
            . '</li>',
            esc_attr(QuestionDraft::FIELD),
            $index,
            esc_attr__('This answer is correct', 'turgor-exam-engine'),
            esc_attr(sprintf(
                /* translators: %d: which answer, counting from one */
                __('Answer %d', 'turgor-exam-engine'),
                $index + 1
            )),
            esc_attr__('Second language', 'turgor-exam-engine'),
            esc_html__('Add image', 'turgor-exam-engine')
        );
    }

    /**
     * One labelled control, so the composer does not repeat this markup eight
     * times with the label wired to the wrong id twice.
     */
    /**
     * "Add image" for a question/answer/explanation field - the site owner, directly:
     * the composer had no way to put an image in a question.
     *
     * WordPress'S OWN MEDIA LIBRARY, NOT A FILE INPUT OF OUR OWN. Re-building
     * upload, crop and alt-text handling here would duplicate a flow
     * WordPress already gets right, and get some part of it wrong that
     * nobody would notice until an editor hit it. quiz-builder.js opens
     * wp.media() and inserts the chosen image's <img> tag into the
     * textarea named here - text/explanation/answer bodies already go
     * through wp_kses_post() on save (see QuestionDraft), which keeps
     * <img>, so nothing on the write side needed to change.
     */
    private static function mediaButton(string $targetId): string
    {
        return sprintf(
            ' <button type="button" class="button tg-compose__media" data-tg-insert-media="%s">%s</button>',
            esc_attr($targetId),
            esc_html__('Add image', 'turgor-exam-engine')
        );
    }

    private static function field(string $id, string $label, string $control, string $help): void
    {
        printf(
            '<p class="tg-compose__field"><label for="tg-q-%s">%s</label>%s%s</p>',
            esc_attr($id),
            esc_html($label),
            wp_kses($control, Kses::allowed()),
            $help === '' ? '' : '<span class="description">' . esc_html($help) . '</span>'
        );
    }

    /**
     * "Single choice" rather than "single", which is a column value.
     */
    public static function typeName(string $type): string
    {
        switch ($type) {
            case 'multiple':
                return __('Multiple choice - more than one answer can be right', 'turgor-exam-engine');
            case 'cloze_answer':
                return __('Fill in the blank - the student types the answer', 'turgor-exam-engine');
            case 'free_answer':
                return __('Free answer - the student types a short answer', 'turgor-exam-engine');
            default:
                return __('Single choice - exactly one answer is right', 'turgor-exam-engine');
        }
    }

    /**
     * @param array{id:int, title:string, type:string, snippet:string} $question
     */
    private static function row(array $question): string
    {
        return sprintf(
            '<li class="tg-builder__step" data-tg-builder-step data-id="%1$d">'
            . '<span class="tg-builder__handle" aria-hidden="true">&#8942;&#8942;</span>'
            . '<span class="tg-builder__name">%2$s%3$s%4$s</span>'
            . '<button type="button" class="button-link tg-builder__remove" data-tg-builder-remove>%5$s</button>'
            . '<input type="hidden" name="%6$s[]" value="%1$d">'
            . '</li>',
            $question['id'],
            esc_html($question['title']),
            self::typeBadge($question['type']),
            $question['snippet'] === ''
                ? ''
                : '<span class="tg-builder__meta">' . esc_html($question['snippet']) . '</span>',
            esc_html__('Remove', 'turgor-exam-engine'),
            esc_attr(self::FIELD)
        );
    }

    /**
     * The type, and whether this engine can mark it.
     *
     * THE WARNING IS THE POINT. A quiz containing one unmarkable question is
     * refused to students entirely - QuizPlayerReadiness counts 14 quizzes in
     * that state - and from the editor that looks like a quiz that will not
     * open, with nothing anywhere explaining it.
     */
    public static function typeBadge(string $type): string
    {
        if ($type === '') {
            return '';
        }

        $markable = QuestionTypes::isAutoGraded($type);

        $note = $markable
            ? ''
            : ' ' . (QuestionTypes::isRealType($type)
                ? __('- this engine cannot mark it, so the quiz will not open', 'turgor-exam-engine')
                : __('- not a recognised question type; this data appears corrupted', 'turgor-exam-engine'));

        return sprintf(
            '<span class="tg-builder__type%s">%s%s</span>',
            $markable ? '' : ' is-unmarkable',
            esc_html(QuestionSearch::snippet($type, 40)),
            esc_html($note)
        );
    }

    /**
     * The picker's search, over admin-ajax.
     *
     * A READ, and checked as one: the nonce proves the request came from a
     * builder screen and the capability proves the caller may edit quizzes.
     * Without the second, any logged-in subscriber could enumerate the
     * question bank - including, for a cloze question, the answer key, which
     * is stored inline in the question text.
     */
    public static function handleSearch(): void
    {
        if (! check_ajax_referer(self::SEARCH_ACTION, 'nonce', false)) {
            wp_send_json_error(['message' => 'bad nonce'], 403);
        }

        if (! current_user_can('edit_posts')) {
            wp_send_json_error(['message' => 'not allowed'], 403);
        }

        $term = isset($_POST['term']) ? sanitize_text_field(wp_unslash($_POST['term'])) : '';

        $exclude = isset($_POST['exclude'])
            ? array_map('absint', (array) wp_unslash($_POST['exclude']))
            : [];

        wp_send_json_success(['questions' => self::decorate(QuestionSearch::find($term, $exclude))]);
    }

    /**
     * Adds the markable verdict to search results.
     *
     * Done here rather than in QuestionSearch, which is a reader and has no
     * business knowing what this grader can score. It matters at the moment of
     * CHOOSING: adding one unmarkable question refuses the whole quiz to
     * students, and the editor would otherwise find that out as a quiz that
     * will not open.
     *
     * @param array<int, array{id:int, title:string, type:string, snippet:string}> $questions
     * @return array<int, array<string, mixed>>
     */
    public static function decorate(array $questions): array
    {
        foreach ($questions as $index => $question) {
            $type     = (string) $question['type'];
            $markable = $type !== '' && QuestionTypes::isAutoGraded($type);

            $questions[$index]['markable'] = $markable;

            // A question with no title of its own has the start of its text
            // as one; its snippet would only say the same thing again.
            $title = rtrim(trim((string) $question['title']), '.…');

            if ($title !== '' && stripos(trim((string) $question['snippet']), $title) === 0) {
                $questions[$index]['snippet'] = '';
            }

            if ($markable || $type === '') {
                $questions[$index]['warning'] = '';
                continue;
            }

            $questions[$index]['warning'] = QuestionTypes::isRealType($type)
                ? __('- this engine cannot mark it, so the quiz will not open', 'turgor-exam-engine')
                : __('- not a recognised question type; this data appears corrupted', 'turgor-exam-engine');
        }

        return $questions;
    }

    /**
     * Writes the posted order. Every guard repeated - see CourseBuilder::save.
     */
    public static function save(int $postId, WP_Post $post): void
    {
        if (BuilderRequest::isAutosave()) {
            return;
        }

        if ($post->post_type !== Types::quiz()) {
            return;
        }

        if (! current_user_can('edit_post', $postId)) {
            return;
        }

        $nonce = isset($_POST[self::NONCE]) ? sanitize_key(wp_unslash($_POST[self::NONCE])) : '';

        if ($nonce === '' || wp_verify_nonce($nonce, self::NONCE) === false) {
            return;
        }

        // ABSENT IS NOT EMPTY. Quick Edit and a bulk status change save the
        // post without drawing this metabox; reading that as "remove every
        // question" would empty a quiz by publishing it. The real form always
        // posts this key - render() emits a 0 sentinel - so absent means
        // "not the metabox", never "no questions".
        if (! isset($_POST[self::FIELD])) {
            return;
        }

        // Created here and not in render(): this is a POST, past the nonce and
        // the capability check, and a GET that writes rows is a row for every
        // quiz anybody ever previewed.
        $quizId = QuizStructure::ensureQuizForPost($postId);

        if ($quizId <= 0) {
            set_transient(self::NOTICE . $postId, [
                __(
                    'This quiz belongs to LearnDash and has not been imported, so its questions were not saved. Run the quiz import first.',
                    'turgor-exam-engine'
                ),
            ], 60);

            return;
        }

        // The settings fieldset. Every value is a number or blank (time
        // limit, pass mark, attempts, questions per page) and
        // QuizSettings::setOwnValue() validates each one again before it is
        // stored; of the use-default boxes only the keys are used.
        $settings = isset($_POST['turgee_quiz_settings']) && is_array($_POST['turgee_quiz_settings'])
            ? array_filter(map_deep(wp_unslash($_POST['turgee_quiz_settings']), 'sanitize_text_field'), 'is_string')
            : null;

        $usesDefault = isset($_POST['turgee_quiz_settings_use_default'])
            ? (array) map_deep(wp_unslash($_POST['turgee_quiz_settings_use_default']), 'sanitize_key')
            : [];

        self::saveSettings(
            $quizId,
            $settings,
            $usesDefault,
            isset($_POST['turgee_quiz_randomize_questions']),
            isset($_POST['turgee_quiz_randomize_answers'])
        );

        // Same gate as the shuffle flags: only when the settings fieldset
        // was on the form, so a Quick Edit cannot switch it off.
        if ($settings !== null) {
            QuizStructure::setOpenToAll($quizId, isset($_POST['turgee_quiz_open_to_all']));

            QuizStructure::setNegativeMarking(
                $quizId,
                isset($_POST['turgee_quiz_negative_marking']),
                isset($_POST['turgee_quiz_negative_rate'])
                    ? (float) sanitize_text_field(wp_unslash($_POST['turgee_quiz_negative_rate'])) / 100
                    : 0.0
            );
        }

        $ids = array_map('absint', (array) wp_unslash($_POST[self::FIELD]));

        // Only the "write a question" field, not the whole of $_POST. It is
        // sanitized field by field where it is parsed: QuestionDraft::
        // fromRequest() runs every value through sanitize_text_field()/
        // sanitize_key()/wp_kses_post().
        //
        // Importing a whole paper from a spreadsheet is Turgor Exam Engine
        // Pro's Quiz Toolkit; this plugin writes questions one at a time.
        $request = [];

        if (isset($_POST[QuestionDraft::FIELD]) && is_array($_POST[QuestionDraft::FIELD])) {
            $request[QuestionDraft::FIELD] = map_deep(wp_unslash($_POST[QuestionDraft::FIELD]), 'wp_kses_post');
        }

        $problems = [];

        // WRITTEN BEFORE THE PAPER IS, so the new question can go on it in the
        // same save. If creating it fails, the reordering the editor also did
        // still lands - losing both because one was wrong would be punishing
        // them twice for one mistake.
        if (QuestionDraft::present($request)) {
            try {
                $ids[] = QuestionWriter::create(QuestionDraft::fromRequest($request));
            } catch (Throwable $e) {
                $problems[] = $e->getMessage();
            }
        }

        try {
            QuizStructure::setQuestions($quizId, $ids);
        } catch (Throwable $e) {
            $problems[] = $e->getMessage();
        }

        if ($problems !== []) {
            set_transient(self::NOTICE . $postId, $problems, 60);
        }

        // This is the one edit path PaperReader's own cache does not just
        // wait out - see PaperReader::quizSkeleton()'s docblock for why
        // that is a deliberate, documented boundary rather than every
        // write path in the codebase being chased down.
        PaperReader::forgetQuiz($quizId);
    }

    /**
     * The four settings' override flags and own values, from renderSettings()'s
     * fields.
     *
     * ABSENT MEANS THE SECTION WAS NEVER DRAWN, NOT "CLEAR EVERYTHING"
     *
     * Same rule save() already applies to the questions FIELD: renderSettings()
     * does not run for a brand-new quiz (no turgee_quizzes row exists yet to
     * attach the flags to), so its very first save has no
     * turgee_quiz_settings key at all - and that must leave every setting
     * exactly as QuizImporter or the schema default left it, not blank it
     * out because a section nobody saw was "empty".
     *
     * THE FLAG DECIDES; THE VALUE FIELD IS NEVER DISABLED
     *
     * A ticked box means "ignore my own value, follow the site default" -
     * setOwnValue() is skipped entirely while it's ticked, so whatever this
     * quiz's own column already held survives untouched (the design's own
     * "unlosable" rule) even though the same request also posted a value
     * for that field, dimmed by JS but not HTML-disabled.
     *
     * @param array<string, string>|null $values      turgee_quiz_settings, or null when the section was not posted
     * @param array<string, string>      $usesDefault turgee_quiz_settings_use_default (only its keys matter)
     */
    private static function saveSettings(
        int $quizId,
        ?array $values,
        array $usesDefault,
        bool $randomizeQuestions,
        bool $randomizeAnswers
    ): void {
        if ($values === null) {
            return;
        }

        foreach (QuizSettings::MANAGED_SETTINGS as $setting) {
            $followsDefault = isset($usesDefault[$setting]);

            QuizSettings::setUsesDefault($quizId, $setting, $followsDefault);

            if ($followsDefault) {
                continue;
            }

            $raw = isset($values[$setting]) ? trim((string) $values[$setting]) : '';

            QuizSettings::setOwnValue($quizId, $setting, $raw === '' ? null : $raw);
        }

        // Same gate as the loop above ($values !== null) -
        // an unchecked checkbox sends no key at all, indistinguishable from
        // "this section never rendered", so the two shuffle flags are only
        // ever written alongside the four settings they sit next to on the
        // same form, never on a POST that skipped this fieldset entirely.
        QuizStructure::setRandomization($quizId, $randomizeQuestions, $randomizeAnswers);
    }

    /**
     * Says what the save could not do.
     *
     * THIS DID NOT EXIST. save() has always written an error transient on a
     * failed write and nothing has ever read it, so a quiz whose paper would
     * not save said so to no one: the editor saw an ordinary "Post updated"
     * and a paper that had not changed.
     */
    public static function notice(): void
    {
        $post = get_post();

        if (! $post instanceof WP_Post || $post->post_type !== Types::quiz()) {
            return;
        }

        $messages = get_transient(self::NOTICE . (int) $post->ID);

        if (! is_array($messages) || $messages === []) {
            return;
        }

        delete_transient(self::NOTICE . (int) $post->ID);

        echo '<div class="notice notice-error"><p>'
            . esc_html__('The quiz was saved, but:', 'turgor-exam-engine')
            . '</p><ul>';

        foreach ($messages as $message) {
            echo '<li>' . esc_html((string) $message) . '</li>';
        }

        echo '</ul></div>';
    }

    private static function pluginFile(): string
    {
        return defined('TURGEE_FILE')
            ? (string) TURGEE_FILE
            : dirname(__DIR__, 2) . '/turgor-exam-engine.php';
    }
}
