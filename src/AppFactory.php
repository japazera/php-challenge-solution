<?php

declare(strict_types=1);

namespace Challenge;

use Challenge\Database\ConnectionFactory;
use Challenge\Http\JsonResponder;
use Challenge\Repositories\VisitorAnalyticsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;
use Slim\Factory\AppFactory as SlimAppFactory;

final class AppFactory
{
    public static function create(): App
    {
        $app = SlimAppFactory::create();
        $app->addBodyParsingMiddleware();

        $pdo = ConnectionFactory::createFromEnvironment();
        $repository = new VisitorAnalyticsRepository($pdo);

        $app->get('/health', function (Request $request, Response $response) use ($pdo): Response {
            $pdo->query('SELECT 1')->fetchColumn();

            return JsonResponder::json($response, [
                'status' => 'ok',
                'database' => 'connected',
            ]);
        });

        $app->get('/api/accounts/{accountId}/visitors/active', function (Request $request, Response $response, array $args) use ($repository): Response {
            $accountId = (int) $args['accountId'];
            $query = $request->getQueryParams();

            $from = is_string($query['from'] ?? null) ? $query['from'] : '';
            $to = is_string($query['to'] ?? null) ? $query['to'] : '';

            $visitors = $repository->activeVisitors($accountId, $from, $to);

            return JsonResponder::json($response, [
                'data' => $visitors,
            ]);
        });

        $app->post('/api/accounts/{accountId}/segments/preview', function (Request $request, Response $response, array $args) use ($repository): Response {
            $accountId = (int) $args['accountId'];
            $body = (array) $request->getParsedBody();

            $rules = is_array($body['rules'] ?? null) ? $body['rules'] : [];
            $limit = $body['limit'] ?? 25;

            $errors = [];

            $visitedPath = $rules['visited_path'] ?? null;
            if (!is_string($visitedPath) || $visitedPath === '') {
                $errors['rules.visited_path'] = 'Must be a non-empty string.';
            }

            $minPageViews = $rules['min_page_views'] ?? null;
            if (!is_int($minPageViews) || $minPageViews < 1) {
                $errors['rules.min_page_views'] = 'Must be an integer >= 1.';
            }

            $identifiedOnly = $rules['identified_only'] ?? null;
            if (!is_bool($identifiedOnly)) {
                $errors['rules.identified_only'] = 'Must be a boolean.';
            }

            $from = $rules['from'] ?? null;
            $to = $rules['to'] ?? null;

            $fromValid = is_string($from) && self::isIsoDate($from);
            $toValid = is_string($to) && self::isIsoDate($to);

            if (!$fromValid) {
                $errors['rules.from'] = 'Must be a date in YYYY-MM-DD format.';
            }
            if (!$toValid) {
                $errors['rules.to'] = 'Must be a date in YYYY-MM-DD format.';
            }
            if ($fromValid && $toValid && $from > $to) {
                $errors['rules.from'] = 'Must be earlier than or equal to "to".';
            }

            if (!is_int($limit) || $limit < 1 || $limit > 100) {
                $errors['limit'] = 'Must be an integer between 1 and 100 (defaults to 25).';
            }

            if ($errors !== []) {
                return JsonResponder::json($response, [
                    'error' => 'validation_failed',
                    'fields' => $errors,
                ], 422);
            }

            $result = $repository->segmentPreview($accountId, [
                'visited_path' => $visitedPath,
                'min_page_views' => $minPageViews,
                'identified_only' => $identifiedOnly,
                'from' => $from,
                'to' => $to,
            ], $limit);

            return JsonResponder::json($response, $result);
        });

        $app->addErrorMiddleware(true, true, true);

        return $app;
    }

    /**
     * Strict YYYY-MM-DD check: rejects malformed strings and impossible dates
     * (e.g. "2026-02-30") that DateTime would otherwise silently roll over.
     */
    private static function isIsoDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}

