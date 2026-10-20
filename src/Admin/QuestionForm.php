<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Read\Passages;
use Turgor\LMS\Read\QuestionCategories;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Render\ProUpsell;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\QuestionWriter;

/**
 * The fields of one question, drawn empty or filled in.
 *
 * ONE FORM, TWO SCREENS. The quiz builder's "Write a new question" and the
 * question bank's editor are the same set of fields posting the same
 * QuestionDraft::FIELD names, so QuestionDraft reads either one and
 * quiz-builder.js drives either one. Two copies would drift on the first
 * change to either.
 *
 * VALUES ARE IN THE FORM'S OWN SHAPE, not the table's: a category is a name,
 * a fill-in-the-blank question is a `template`, and an answer's correctness is
 * `correct`. That is what lets a form that failed to save be drawn again from
 * exactly what was posted (fromRaw()) and an existing question be drawn from
 * its rows (fromQuestion()) by the same render().
 *
 * @phpstan-type FormValues array{
 *   type:string, points:string, partial_marking:bool, negative_points:string,
 *   category:string, difficulty:string, topic:string, subtopic:string,
 *   text:string, template:string, title:string, hint:string,
 *   explanation:string, text_alt:string, explanation_alt:string,
 *   answers:list<array{text:string, text_alt:string, correct:bool, points:string}>
 * }
 */
final class QuestionForm
{
    /** Empty rows a choice question starts with, so there is somewhere to type. */
    private const MIN_ROWS = 4;

    /**
     * @return array<string, mixed>
     */
    public static function blank(): array
    {
        return [
            'type'            => 'single',
            'points'          => '1',
            'partial_marking' => false,
            'negative_points' => '',
            'category'        => '',
            'difficulty'      => '',
            'topic'           => '',
            'subtopic'        => '',
            'passage'         => '',
            'passage_text'    => '',
            'text'            => '',
            'template'        => '',
            'title'           => '',
            'hint'            => '',
            'explanation'     => '',
            'text_alt'        => '',
            'explanation_alt' => '',
            'answers'         => [],
        ];
    }

    /**
     * What was posted, back in the form's shape - for drawing a form that
     * failed to save exactly as the editor left it.
     *
     * @param array<string, mixed> $raw The QuestionDraft::FIELD array, already kses'd.
     * @return array<string, mixed>
     */
    public static function fromRaw(array $raw): array
    {
        $values = self::blank();

        foreach (['type', 'points', 'negative_points', 'category', 'difficulty', 'topic', 'subtopic',
                  'passage', 'passage_text', 'text', 'template', 'title', 'hint', 'explanation', 'text_alt', 'explanation_alt', 'tf_correct'] as $key) {
            if (isset($raw[$key]) && is_scalar($raw[$key])) {
                $values[$key] = (string) $raw[$key];
            }
        }

        $values['partial_marking'] = ! empty($raw['partial_marking']);

        if (isset($raw['answers']) && is_array($raw['answers'])) {
            foreach ($raw['answers'] as $answer) {
                if (! is_array($answer)) {
                    continue;
                }

                $values['answers'][] = [
                    'text'     => (string) ($answer['text'] ?? ''),
                    'text_alt' => (string) ($answer['text_alt'] ?? ''),
                    'correct'  => ! empty($answer['correct']),
                    'points'   => isset($answer['points']) && is_scalar($answer['points']) ? (string) $answer['points'] : '',
                    'match_text' => (string) ($answer['match_text'] ?? ''),
                ];
            }
        }

        return $values;
    }

    /**
     * An existing question, in the form's shape. Null when there is no such
     * question.
     *
     * @return array<string, mixed>|null
     */
    public static function fromQuestion(int $questionId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            Tables::questions(),
            $questionId
        ));

        if ($row === null) {
            return null;
        }

        $answers = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT text, text_alt, is_correct, points, match_text FROM %i
              WHERE question_id = %d ORDER BY position ASC, id ASC',
            Tables::questionAnswers(),
            $questionId
        ));

        $values = self::blank();

        $values['type']            = (string) $row->type;
        $values['points']          = self::number($row->points);
        $values['partial_marking'] = (int) $row->partial_marking === 1;
        $values['negative_points'] = $row->negative_points === null ? '' : self::number($row->negative_points);
        $values['category']        = QuestionCategories::name($row->category_id === null ? null : (int) $row->category_id);
        $values['difficulty']      = (string) ($row->difficulty ?? '');
        $values['topic']           = (string) ($row->topic ?? '');
        $values['subtopic']        = (string) ($row->subtopic ?? '');

        if ($row->passage_id !== null) {
            $passage = Passages::forIds([(int) $row->passage_id])[(int) $row->passage_id] ?? null;

            $values['passage']      = $passage['title'] ?? '';
            $values['passage_text'] = $passage['text'] ?? '';
        }
        $values['text']            = (string) $row->text;
        $values['title']           = (string) $row->title;
        $values['hint']            = (string) ($row->hint ?? '');
        $values['explanation']     = (string) ($row->explanation ?? '');
        $values['text_alt']        = (string) ($row->text_alt ?? '');
        $values['explanation_alt'] = (string) ($row->explanation_alt ?? '');

        if ($values['type'] === 'cloze_answer') {
            $values['template'] = isset($answers[0]) ? (string) $answers[0]->text : '';
        } else {
            foreach ($answers as $answer) {
                $values['answers'][] = [
                    'text'     => (string) $answer->text,
                    'text_alt' => (string) ($answer->text_alt ?? ''),
                    'correct'    => (int) $answer->is_correct === 1,
                    'points'     => $answer->points === null ? '' : self::number($answer->points),
                    'match_text' => (string) ($answer->match_text ?? ''),
                ];
            }
        }

        return $values;
    }

    /**
     * Every field, in the order an editor fills them in.
     *
     * @param array<string, mixed> $values From blank(), fromRaw() or fromQuestion().
     */
    public static function render(array $values): void
    {
        $values = array_merge(self::blank(), $values);
        $field  = esc_attr(QuestionDraft::FIELD);

        self::field(
            'text',
            __('Question', 'turgor-exam-engine'),
            '<textarea id="tg-q-text" name="' . $field . '[text]" rows="4" '
                . 'class="large-text" placeholder="'
                . esc_attr__('What is being asked?', 'turgor-exam-engine') . '">'
                . esc_textarea((string) $values['text']) . '</textarea>'
                . self::mediaButton('tg-q-text'),
            __('Basic HTML is kept, so superscripts and formulae survive.', 'turgor-exam-engine')
        );

        self::renderPassage($values);
        self::renderTypeAndPoints($values);
        self::renderTemplate($values);
        self::renderTrueFalse($values);
        self::renderAnswers($values);

        self::field(
            'title',
            __('Title', 'turgor-exam-engine'),
            '<input type="text" id="tg-q-title" name="' . $field . '[title]" '
                . 'class="regular-text" value="' . esc_attr((string) $values['title']) . '">',
            __('Only for finding it later. Left blank, the question itself is used.', 'turgor-exam-engine')
        );

        self::field(
            'hint',
            __('Hint', 'turgor-exam-engine'),
            '<textarea id="tg-q-hint" name="' . $field . '[hint]" rows="2" class="large-text">'
                . esc_textarea((string) $values['hint']) . '</textarea>',
            __('Shown to a student who asks for it while answering. Optional.', 'turgor-exam-engine')
        );

        self::field(
            'explanation',
            __('Explanation', 'turgor-exam-engine'),
            '<textarea id="tg-q-explanation" name="' . $field . '[explanation]" rows="2" class="large-text">'
                . esc_textarea((string) $values['explanation']) . '</textarea>'
                . self::mediaButton('tg-q-explanation'),
            __('Shown after the quiz is submitted. Optional.', 'turgor-exam-engine')
        );

        // After the answers: category, difficulty and topic are optional and
        // used to push the answers - the part everybody has to fill in - off
        // the screen.
        self::renderClassification($values);
        self::renderSecondLanguage($values);
    }

    /**
     * One answer row. Public so "Add another answer" has a server-drawn row
     * to clone, and so the quiz builder's own answerRow() can delegate here.
     *
     * The same row serves every type that has rows, with the parts that do
     * not apply hidden by quiz-builder.js (data-tg-only-type and
     * data-tg-not-type, space-separated type lists): the "correct" tick for
     * choices and accepted answers, the partner box for a matching pair, the
     * score box for a point on a rating scale.
     *
     * The score box doubles as an imported answer's own marks on a
     * per-option paper. Hidden for every other type but still posted, so an
     * edit that only fixes a typo does not quietly re-price the question.
     *
     * @param array{text?:string, text_alt?:string, correct?:bool, points?:string, match_text?:string} $answer
     */
    public static function answerRow(int $index, array $answer = []): string
    {
        $name = esc_attr(QuestionDraft::FIELD) . '[answers][' . $index . ']';

        return sprintf(
            '<li class="tg-compose__answer" data-tg-answer>'
            . '<label class="tg-compose__correct" data-tg-not-type="sort_answer matrix_sort_answer assessment_answer">'
            . '<input type="checkbox" name="%1$s[correct]" value="1" data-tg-correct%2$s>'
            . '<span class="screen-reader-text">%3$s</span></label>'
            . '<input type="text" class="large-text" name="%1$s[text]" placeholder="%4$s" value="%5$s">'
            . '<button type="button" class="button tg-compose__media" data-tg-insert-media-answer>%6$s</button>'
            . '<input type="text" class="large-text tg-compose__match" name="%1$s[match_text]" placeholder="%7$s" value="%8$s" data-tg-only-type="matrix_sort_answer">'
            . '<label class="tg-compose__score" data-tg-only-type="assessment_answer">%9$s '
            . '<input type="number" class="small-text" step="any" min="0" name="%1$s[points]" value="%10$s"></label>'
            . '<input type="text" class="large-text tg-compose__alt-input" name="%1$s[text_alt]" placeholder="%11$s" value="%12$s">'
            . '</li>',
            $name,
            empty($answer['correct']) ? '' : ' checked="checked"',
            esc_attr__('This answer is correct', 'turgor-exam-engine'),
            esc_attr(sprintf(
                /* translators: %d: which answer, counting from one */
                __('Answer %d', 'turgor-exam-engine'),
                $index + 1
            )),
            esc_attr((string) ($answer['text'] ?? '')),
            esc_html__('Add image', 'turgor-exam-engine'),
            esc_attr__('Its match', 'turgor-exam-engine'),
            esc_attr((string) ($answer['match_text'] ?? '')),
            esc_html__('Score', 'turgor-exam-engine'),
            esc_attr((string) ($answer['points'] ?? '')),
            esc_attr__('Second language', 'turgor-exam-engine'),
            esc_attr((string) ($answer['text_alt'] ?? ''))
        );
    }

    /**
     * The type's short name, for lists and badges: "Matching" rather than
     * the stored "matrix_sort_answer". An unknown type is shown as stored.
     */
    public static function shortTypeName(string $type): string
    {
        switch ($type) {
            case 'single':
                return __('Single choice', 'turgor-exam-engine');
            case 'multiple':
                return __('Multiple choice', 'turgor-exam-engine');
            case 'cloze_answer':
                return __('Fill in the blank', 'turgor-exam-engine');
            case 'free_answer':
                return __('Free answer', 'turgor-exam-engine');
            case 'sort_answer':
                return __('Sorting', 'turgor-exam-engine');
            case 'matrix_sort_answer':
                return __('Matching', 'turgor-exam-engine');
            case 'assessment_answer':
                return __('Rating scale', 'turgor-exam-engine');
            case 'essay':
                return __('Essay', 'turgor-exam-engine');
            default:
                return $type;
        }
    }

    public static function typeName(string $type): string
    {
        switch ($type) {
            case QuestionDraft::TRUE_FALSE:
                return __('True or false - the student picks one of two', 'turgor-exam-engine');
            case 'multiple':
                return __('Multiple choice - more than one answer can be right', 'turgor-exam-engine');
            case 'cloze_answer':
                return __('Fill in the blank - the student types the answer', 'turgor-exam-engine');
            case 'free_answer':
                return __('Free answer - the student types a short answer or a number', 'turgor-exam-engine');
            case 'sort_answer':
                return __('Sorting - the student puts items in the right order', 'turgor-exam-engine');
            case 'matrix_sort_answer':
                return __('Matching - the student pairs each item with its match', 'turgor-exam-engine');
            case 'assessment_answer':
                return __('Rating scale - each point on the scale earns its own score', 'turgor-exam-engine');
            case 'essay':
                return __('Essay - the student writes an answer that you mark by hand', 'turgor-exam-engine');
            default:
                return __('Single choice - exactly one answer is right', 'turgor-exam-engine');
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function renderTypeAndPoints(array $values): void
    {
        $field = esc_attr(QuestionDraft::FIELD);
        $type  = (string) $values['type'];

        $options = '';

        // A question of a type this engine cannot mark (imported from
        // LearnDash) is listed as what it is, so opening it does not quietly
        // turn it into single choice - the editor has to choose to.
        if ($type !== QuestionDraft::TRUE_FALSE && ! in_array($type, QuestionWriter::CREATABLE, true)) {
            $options .= sprintf(
                '<option value="%s" selected="selected">%s</option>',
                esc_attr($type),
                esc_html(sprintf(
                    /* translators: %s: the stored question type */
                    __('%s (cannot be marked - choose another type)', 'turgor-exam-engine'),
                    $type
                ))
            );
        }

        foreach (array_merge(['single', QuestionDraft::TRUE_FALSE], array_slice(QuestionWriter::CREATABLE, 1)) as $creatable) {
            $options .= sprintf(
                '<option value="%s"%s>%s</option>',
                esc_attr($creatable),
                selected($type, $creatable, false),
                esc_html(self::typeName($creatable))
            );
        }

        echo '<div class="tg-compose__row">';

        self::field(
            'type',
            __('Type', 'turgor-exam-engine'),
            '<select id="tg-q-type" name="' . $field . '[type]" data-tg-q-type>' . $options . '</select>'
                . (Menu::docsUrl('question-types') === '' ? '' : sprintf(
                    '<a class="tg-compose__help" href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                    esc_url(Menu::docsUrl('question-types')),
                    esc_html__('How each type works', 'turgor-exam-engine')
                )),
            __('Only types this engine can mark by itself.', 'turgor-exam-engine')
        );

        self::field(
            'points',
            __('Marks', 'turgor-exam-engine'),
            '<input type="number" id="tg-q-points" name="' . $field . '[points]" '
                . 'value="' . esc_attr((string) $values['points']) . '" min="0.0001" step="any" class="small-text">',
            ''
        );

        // Multiple choice only, and only Exam Mode reads it - the standard
        // player marks the exact set. Without Pro the field is left out and
        // the stored value rides along hidden, so saving here never clears
        // a setting Pro will read once it is installed.
        if (ProUpsell::proActive()) {
            printf(
                '<p class="tg-compose__field" data-tg-only-type="multiple"><label for="tg-q-partial">%s</label>'
                . '<label><input type="checkbox" id="tg-q-partial" name="%s[partial_marking]" value="1"%s> %s</label>'
                . '<span class="description">%s</span></p>',
                esc_html__('Partial marks', 'turgor-exam-engine'),
                esc_attr(QuestionDraft::FIELD),
                empty($values['partial_marking']) ? '' : ' checked="checked"',
                esc_html__('Partly right earns a share', 'turgor-exam-engine'),
                esc_html__(
                    'Used by Exam Mode in Turgor Exam Engine Pro (JEE Advanced style): some of the correct options and no wrong one earns that share of the marks. The standard quiz player always marks only the exact set as right.',
                    'turgor-exam-engine'
                )
            );
        } elseif (! empty($values['partial_marking'])) {
            printf('<input type="hidden" name="%s[partial_marking]" value="1">', esc_attr(QuestionDraft::FIELD));
        }

        self::field(
            'negative',
            __('Negative marks', 'turgor-exam-engine'),
            '<input type="number" id="tg-q-negative" name="' . $field . '[negative_points]" '
                . 'value="' . esc_attr((string) $values['negative_points']) . '" min="0" step="any" class="small-text" placeholder="'
                . esc_attr__('quiz default', 'turgor-exam-engine') . '">',
            __('Leave blank to use the quiz\'s rate. A number here (0 included) replaces it for this question, subtracted when wrong - while Negative marking is on in the quiz\'s settings.', 'turgor-exam-engine')
        );

        echo '</div>';
    }

    /**
     * The reading text this question sits under, if any. Folded away unless
     * the question already has one, so a plain question's form is unchanged.
     *
     * @param array<string, mixed> $values
     */
    private static function renderPassage(array $values): void
    {
        $field = esc_attr(QuestionDraft::FIELD);
        $open  = trim((string) $values['passage']) !== '';

        $datalist = '';

        foreach (Passages::titles() as $title) {
            $datalist .= sprintf('<option value="%s">', esc_attr($title));
        }

        printf(
            '<details class="tg-compose__passage"%s><summary>%s</summary><p class="description">%s</p>',
            $open ? ' open' : '',
            esc_html__('Reading passage (optional)', 'turgor-exam-engine'),
            esc_html__('A text, table or diagram that several questions are about. Give it a title; questions with the same title share the same text, and students see it above each of them.', 'turgor-exam-engine')
        );

        self::field(
            'passage',
            __('Passage title', 'turgor-exam-engine'),
            '<input type="text" id="tg-q-passage" name="' . $field . '[passage]" class="regular-text" list="tg-q-passage-list" '
                . 'value="' . esc_attr((string) $values['passage']) . '">'
                . '<datalist id="tg-q-passage-list">' . $datalist . '</datalist>',
            __('Type an existing title to reuse that passage, or a new one to make it. Clear it to take the question off its passage.', 'turgor-exam-engine')
        );

        self::field(
            'passage-text',
            __('Passage text', 'turgor-exam-engine'),
            '<textarea id="tg-q-passage-text" name="' . $field . '[passage_text]" rows="6" class="large-text">'
                . esc_textarea((string) $values['passage_text']) . '</textarea>'
                . self::mediaButton('tg-q-passage-text'),
            __('Needed for a new passage. Changing it here changes it for every question that uses it.', 'turgor-exam-engine')
        );

        echo '</details>';
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function renderClassification(array $values): void
    {
        $field = esc_attr(QuestionDraft::FIELD);

        $datalist = '';

        foreach (QuestionCategories::all() as $name) {
            $datalist .= sprintf('<option value="%s">', esc_attr($name));
        }

        $difficultyOptions = '<option value="">' . esc_html__('Not set', 'turgor-exam-engine') . '</option>';

        foreach (QuestionWriter::DIFFICULTIES as $difficulty) {
            $difficultyOptions .= sprintf(
                '<option value="%s"%s>%s</option>',
                esc_attr($difficulty),
                selected((string) $values['difficulty'], $difficulty, false),
                esc_html(self::difficultyName($difficulty))
            );
        }

        echo '<div class="tg-compose__row">';

        self::field(
            'category',
            __('Category', 'turgor-exam-engine'),
            '<input type="text" id="tg-q-category" name="' . $field . '[category]" '
                . 'class="regular-text" list="tg-q-category-list" value="' . esc_attr((string) $values['category']) . '">'
                . '<datalist id="tg-q-category-list">' . $datalist . '</datalist>',
            __('Optional. Type an existing one to reuse it, or a new name to create it.', 'turgor-exam-engine')
        );

        self::field(
            'difficulty',
            __('Difficulty', 'turgor-exam-engine'),
            '<select id="tg-q-difficulty" name="' . $field . '[difficulty]">' . $difficultyOptions . '</select>',
            ''
        );

        echo '</div><div class="tg-compose__row">';

        self::field(
            'topic',
            __('Topic', 'turgor-exam-engine'),
            '<input type="text" id="tg-q-topic" name="' . $field . '[topic]" class="regular-text" '
                . 'value="' . esc_attr((string) $values['topic']) . '">',
            __('Optional. A student\'s results are broken down by topic and subtopic in the dashboard.', 'turgor-exam-engine')
        );

        self::field(
            'subtopic',
            __('Subtopic', 'turgor-exam-engine'),
            '<input type="text" id="tg-q-subtopic" name="' . $field . '[subtopic]" class="regular-text" '
                . 'value="' . esc_attr((string) $values['subtopic']) . '">',
            ''
        );

        echo '</div>';
    }

    public static function difficultyName(string $difficulty): string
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
     * @param array<string, mixed> $values
     */
    private static function renderTemplate(array $values): void
    {
        printf(
            '<div class="tg-compose__cloze" data-tg-cloze hidden>'
            . '<p class="tg-compose__field"><label for="tg-q-template">%s</label>'
            . '<textarea id="tg-q-template" name="%s[template]" rows="3" class="large-text" '
            . 'placeholder="%s">%s</textarea>'
            . '<span class="description">%s</span></p></div>',
            esc_html__('Sentence with gaps', 'turgor-exam-engine'),
            esc_attr(QuestionDraft::FIELD),
            esc_attr__('The powerhouse of the cell is the {mitochondrion}.', 'turgor-exam-engine'),
            esc_textarea((string) $values['template']),
            esc_html__(
                'Put each answer in braces. {one|3} is worth 3 marks; {[one][two]} accepts either. Matching ignores case, and every gap must be right.',
                'turgor-exam-engine'
            )
        );
    }

    /**
     * Which of True and False is right, shown only for the true/false shortcut.
     *
     * @param array<string, mixed> $values
     */
    private static function renderTrueFalse(array $values): void
    {
        $shown   = (string) $values['type'] === QuestionDraft::TRUE_FALSE;
        $correct = (string) ($values['tf_correct'] ?? 'true') === 'false' ? 'false' : 'true';

        printf(
            '<p class="tg-compose__field" data-tg-only-type="%1$s"%2$s><span class="tg-compose__label">%3$s</span>'
            . '<label><input type="radio" name="%4$s[tf_correct]" value="true"%5$s> %6$s</label> '
            . '<label><input type="radio" name="%4$s[tf_correct]" value="false"%7$s> %8$s</label></p>',
            esc_attr(QuestionDraft::TRUE_FALSE),
            $shown ? '' : ' hidden',
            esc_html__('The correct answer is', 'turgor-exam-engine'),
            esc_attr(QuestionDraft::FIELD),
            $correct === 'true' ? ' checked="checked"' : '',
            esc_html__('True', 'turgor-exam-engine'),
            $correct === 'false' ? ' checked="checked"' : '',
            esc_html__('False', 'turgor-exam-engine')
        );
    }

    /**
     * Choice options, or a free-answer question's accepted answers - the
     * same rows either way, with the words around them changed by
     * quiz-builder.js to fit the type.
     *
     * @param array<string, mixed> $values
     */
    private static function renderAnswers(array $values): void
    {
        $labels = [
            ['single multiple', __('Answers', 'turgor-exam-engine'),
                __('Tick every answer that is correct. Blank rows are ignored.', 'turgor-exam-engine')],
            ['free_answer', __('Accepted answers', 'turgor-exam-engine'),
                __('One accepted answer per row, ticked. A student\'s answer is right if it matches any ticked row, ignoring case and extra spaces. For a numerical answer, write a range as 6300..6400 and any number from 6300 to 6400 is accepted (GATE / IIT JAM style).', 'turgor-exam-engine')],
            ['sort_answer', __('Items, in the right order', 'turgor-exam-engine'),
                __('Write the items top to bottom in their correct order. Students see them shuffled and put them back in order; only the exact order is right.', 'turgor-exam-engine')],
            ['matrix_sort_answer', __('Pairs', 'turgor-exam-engine'),
                __('Each row is an item and its match, such as a country and its capital. Students see the matches shuffled and pick one for each item; every pair must be right.', 'turgor-exam-engine')],
            ['assessment_answer', __('Points on the scale', 'turgor-exam-engine'),
                __('Each row is one point on the scale, in order (for example "Strongly disagree" to "Strongly agree"), with the score it earns. There is no wrong point; the question is worth its top score.', 'turgor-exam-engine')],
        ];

        $legend = '';
        $help   = '';

        foreach ($labels as [$types, $title, $text]) {
            $shown   = in_array((string) $values['type'], explode(' ', $types), true);
            $legend .= sprintf('<span data-tg-only-type="%s"%s>%s</span>', esc_attr($types), $shown ? '' : ' hidden', esc_html($title));
            $help   .= sprintf('<p class="description" data-tg-only-type="%s"%s>%s</p>', esc_attr($types), $shown ? '' : ' hidden', esc_html($text));
        }

        // An essay has no rows; say what happens instead. Outside the
        // fieldset, which is hidden for an essay.
        printf(
            '<p class="description tg-compose__essay" data-tg-only-type="essay"%s>%s</p>',
            (string) $values['type'] === 'essay' ? '' : ' hidden',
            esc_html__('Students write their answer in a text box. After they submit, it waits on Turgor Exam Engine -> Results for you to read and give it marks, up to the Marks above; the rest of the paper is marked straight away.', 'turgor-exam-engine')
        );

        printf(
            '<fieldset class="tg-compose__answers" data-tg-choice data-type="%s"><legend>%s</legend>%s',
            esc_attr((string) $values['type']),
            wp_kses($legend, Kses::allowed()),
            wp_kses($help, Kses::allowed())
        );

        echo '<ol class="tg-compose__list" data-tg-answers>';

        $answers = is_array($values['answers']) ? array_values($values['answers']) : [];
        $count   = max(count($answers), self::MIN_ROWS);

        for ($i = 0; $i < $count; $i++) {
            echo wp_kses(self::answerRow($i, $answers[$i] ?? []), Kses::allowed());
        }

        echo '</ol>';

        printf(
            '<button type="button" class="button" data-tg-add-answer>%s</button>',
            esc_html__('Add another answer', 'turgor-exam-engine')
        );

        echo '</fieldset>';
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function renderSecondLanguage(array $values): void
    {
        $field = esc_attr(QuestionDraft::FIELD);
        $open  = trim((string) $values['text_alt']) !== '' || trim((string) $values['explanation_alt']) !== '';

        printf(
            '<details class="tg-compose__alt"%s><summary>%s</summary><p class="description">%s</p>',
            $open ? ' open' : '',
            esc_html__('Second language (optional)', 'turgor-exam-engine'),
            esc_html__('The same question in another language, such as Hindi. Students can switch between the two on the exam screen. Each answer row now has a second box for its translation.', 'turgor-exam-engine')
        );

        self::field(
            'text-alt',
            __('Question, second language', 'turgor-exam-engine'),
            '<textarea id="tg-q-text-alt" name="' . $field . '[text_alt]" rows="3" class="large-text" lang="">'
                . esc_textarea((string) $values['text_alt']) . '</textarea>',
            ''
        );

        self::field(
            'explanation-alt',
            __('Explanation, second language', 'turgor-exam-engine'),
            '<textarea id="tg-q-explanation-alt" name="' . $field . '[explanation_alt]" rows="2" class="large-text">'
                . esc_textarea((string) $values['explanation_alt']) . '</textarea>',
            ''
        );

        echo '</details>';
    }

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
     * A decimal column as a person would type it: "1.0000" is "1".
     */
    private static function number(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }
}
