<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Cli\ImportCommand;
use Throwable;

/**
 * One migration, in steps small enough to survive shared hosting.
 *
 * WHY A STATE MACHINE AND NOT A BUTTON
 *
 * 27,035 questions do not fit in one PHP request, and a run that dies halfway
 * with no record of where it got to is worse than one that never started. The
 * importers already batch - each takes an offset and reports whether it is
 * done - but the caller had to know which ones existed, in what order, and
 * when to stop. On the Tools page that caller was a human, pressing "Import
 * questions" repeatedly and reading a wall of text to find out whether to
 * press it again.
 *
 * This is that knowledge, written down once: the order of the stages, where
 * each one has got to, and how far through the whole thing that is. The screen
 * calls step() in a loop and draws a bar.
 *
 * PURE ENOUGH TO TEST. It takes a state array and returns the next one, so the
 * ordering, the resumption and the progress arithmetic are all exercised
 * without a browser or an admin-ajax round trip.
 *
 * THE ORDER IS NOT ARBITRARY
 *
 * Questions before quizzes, because a quiz's paper is built by joining
 * placements to questions that must already be in the bank - QuizImporter
 * skips a placement whose question the bank never took. Quizzes before
 * courses, so a course's lessons can point at quizzes that exist. Attempts
 * last, because they reference both.
 */
final class ImportRun
{
    /** In order. Each name is a method on this class. */
    public const STAGES = ['questions', 'quizzes', 'courses', 'attempts'];

    /**
     * Rows per request.
     *
     * Questions are the big one and the slowest per row - each carries its
     * answers - so it gets the smaller batch. These are deliberately modest:
     * the cost of a batch being too small is another round trip, and the cost
     * of it being too large is a timeout on the host least able to afford one.
     */
    public const BATCH = [
        'questions' => 200,
        'quizzes'   => 25,
        'courses'   => 1,
        'attempts'  => 50,
    ];

    /**
     * Where a run begins.
     *
     * @return array{stage:string, offset:int}
     */
    public static function start(): array
    {
        return ['stage' => self::STAGES[0], 'offset' => 0];
    }

    /**
     * Runs one batch and says what comes next.
     *
     * @param array{stage?:string, offset?:int} $state
     * @return array{
     *   stage:string, label:string, offset:int,
     *   next:array{stage:string,offset:int}|null,
     *   done:bool, progress:int, message:string, errors:list<string>
     * }
     */
    public static function step(array $state): array
    {
        $stage  = isset($state['stage']) ? (string) $state['stage'] : self::STAGES[0];
        $offset = isset($state['offset']) ? max(0, (int) $state['offset']) : 0;

        if (! in_array($stage, self::STAGES, true)) {
            // An unknown stage is a request that has been tampered with or a
            // page left open across an upgrade. Starting over is safe - every
            // importer is idempotent - and is the only answer that finishes.
            $stage  = self::STAGES[0];
            $offset = 0;
        }

        try {
            $result = self::runStage($stage, $offset);
        } catch (Throwable $e) {
            // A failed stage stops the run rather than skipping to the next
            // one. The stages depend on each other in order, so carrying on
            // would build quizzes out of questions that are not there and
            // report success.
            return [
                'stage'    => $stage,
                'label'    => self::label($stage),
                'offset'   => $offset,
                'next'     => null,
                'done'     => false,
                'progress' => self::progress($stage, $offset),
                'message'  => $e->getMessage(),
                'errors'   => [$e->getMessage()],
            ];
        }

        $finishedStage = (bool) ($result['done'] ?? true);
        $nextOffset    = $offset + self::BATCH[$stage];

        $next = $finishedStage
            ? self::nextStage($stage)
            : ['stage' => $stage, 'offset' => $nextOffset];

        return [
            'stage'    => $stage,
            'label'    => self::label($stage),
            'offset'   => $offset,
            'next'     => $next,
            'done'     => $next === null,
            'progress' => $next === null ? 100 : self::progress(
                $next['stage'],
                $next['offset']
            ),
            'message'  => self::describe($stage, $result),
            'errors'   => array_map('strval', (array) ($result['errors'] ?? [])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function runStage(string $stage, int $offset): array
    {
        switch ($stage) {
            case 'questions':
                return QuestionImporter::importAll(self::BATCH['questions'], $offset);

            case 'quizzes':
                return QuizImporter::importAll(self::BATCH['quizzes'], $offset);

            case 'attempts':
                return AttemptImporter::importAll(self::BATCH['attempts'], $offset);

            default:
                return self::runCourse($offset);
        }
    }

    /**
     * One course per request.
     *
     * A course is not row-batched - runCourse rebuilds its structure,
     * enrollment and progress together, and splitting that would leave a
     * course half-imported between requests. One at a time is the smallest
     * honest unit.
     *
     * @return array<string, mixed>
     */
    private static function runCourse(int $index): array
    {
        $courses = self::courseIds();

        if (! isset($courses[$index])) {
            return ['done' => true, 'courses' => 0];
        }

        $result = ImportCommand::runCourse($courses[$index]);

        return [
            'done'    => $index + 1 >= count($courses),
            'courses' => 1,
            'title'   => get_the_title($courses[$index]),
            'errors'  => CourseStructureImporter::notes(),
        ];
    }

    /**
     * @return int[]
     */
    public static function courseIds(): array
    {
        /** @var int[] $ids */
        $ids = get_posts([
            'post_type'        => 'sfwd-courses',
            'post_status'      => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page'   => -1,
            // ORDERED, and by something that does not move. The offset IS the
            // index into this list, so a run that reordered between requests
            // would import one course twice and skip another.
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'fields'           => 'ids',
            'suppress_filters' => false,
        ]);

        return array_map('intval', $ids);
    }

    /**
     * @return array{stage:string,offset:int}|null
     */
    private static function nextStage(string $stage): ?array
    {
        $index = array_search($stage, self::STAGES, true);

        if ($index === false || ! isset(self::STAGES[$index + 1])) {
            return null;
        }

        return ['stage' => self::STAGES[$index + 1], 'offset' => 0];
    }

    /**
     * How far through the whole migration this is, as a percentage.
     *
     * Each stage owns an equal slice, and progress inside a slice is the
     * offset against that stage's own total. Equal slices are a lie about
     * time - questions take far longer than courses - but a bar that moves
     * steadily and lands on 100 is more use than one weighted by a duration
     * nobody can predict on an unknown host.
     */
    public static function progress(string $stage, int $offset): int
    {
        $index = array_search($stage, self::STAGES, true);

        if ($index === false) {
            return 0;
        }

        $slice  = 100 / count(self::STAGES);
        $total  = self::total($stage);
        $inside = $total > 0 ? min(1.0, $offset / $total) : 1.0;

        return (int) min(99, round(($index + $inside) * $slice));
    }

    /**
     * How many things a stage has to get through.
     */
    public static function total(string $stage): int
    {
        global $wpdb;

        switch ($stage) {
            case 'questions':
                return self::countRows(LearnDashTables::question());

            case 'quizzes':
                return self::countRows(LearnDashTables::master());

            case 'attempts':
                return self::countRows(LearnDashTables::statisticRef());

            default:
                unset($wpdb);

                return count(self::courseIds());
        }
    }

    private static function countRows(string $table): int
    {
        global $wpdb;

        if (! LearnDashTables::exists($table)) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table));
    }

    public static function label(string $stage): string
    {
        switch ($stage) {
            case 'questions':
                return __('Questions and answers', 'turgor-exam-engine');
            case 'quizzes':
                return __('Quizzes and their papers', 'turgor-exam-engine');
            case 'attempts':
                return __('Quiz attempts', 'turgor-exam-engine');
            default:
                return __('Courses, lessons and progress', 'turgor-exam-engine');
        }
    }

    /**
     * A sentence about what the batch just did.
     *
     * @param array<string, mixed> $result
     */
    private static function describe(string $stage, array $result): string
    {
        if ($stage === 'courses') {
            $title = isset($result['title']) ? (string) $result['title'] : '';

            return $title === ''
                ? __('Course imported.', 'turgor-exam-engine')
                : sprintf(
                    /* translators: %s: a course title */
                    __('Imported %s', 'turgor-exam-engine'),
                    $title
                );
        }

        $parts = [];

        foreach (['questions', 'answers', 'quizzes', 'placements', 'attempts', 'skipped'] as $key) {
            if (! empty($result[$key])) {
                $parts[] = $result[$key] . ' ' . $key;
            }
        }

        return $parts === []
            ? __('Nothing left to do here.', 'turgor-exam-engine')
            : implode(', ', $parts);
    }
}
