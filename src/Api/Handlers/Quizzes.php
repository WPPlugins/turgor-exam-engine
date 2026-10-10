<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Read\QuizReader;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET turgee/v1/quizzes?lesson={id} - the quizzes a lesson presents.
 *
 * Shape fixed by QuizDto: id, title, lesson_id, url. All four non-nullable in
 * Kotlin, and `lesson_id` is the one the legacy never sent - so every quiz the
 * app has received has carried 0 in that field. Emitting it is additive and
 * fixes a real defect.
 *
 * The `lesson` parameter is a STEP id - a lesson or a topic. The app treats
 * them as one flat sequence, so the endpoint has to as well; `lesson_id` in
 * the response echoes whatever was asked for, which is what the app matches
 * against.
 *
 * Two queries: the placement, then one get_posts() that primes the cache the
 * title and permalink are read from.
 */
final class Quizzes
{
    public static function handle(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response(
            QuizReader::forStep((int) $request->get_param('lesson')),
            200
        );
    }
}
