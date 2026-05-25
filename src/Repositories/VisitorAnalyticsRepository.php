<?php

declare(strict_types=1);

namespace Challenge\Repositories;

use PDO;

final class VisitorAnalyticsRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Returns active visitors for an account.
     *
     * Fixes applied to the original query:
     * 1. Cartesian product → pre-aggregate in CTEs
     * page_views and identity_events were joined directly, producing N×M rows per visitor.
     * Each table is now aggregated independently in its own CTE before joining to visitors.
     *
     * 2. Date filter operator precedence → filter inside the CTE
     * The original AND … OR … evaluated as (account_id = X AND from_date) OR to_date, leaking
     * rows from other accounts.
     * The date range is now an explicit >= :from_date AND <= :to_date inside pv_agg, and the
     * outer WHERE only filters account_id.
     *
     * 3. Wrong email selection → latest by occurred_at
     * MAX(email) picked alphabetically ('ana@…' over 'ana.silva@…').
     * The ie_latest CTE now picks the identity event with the highest occurred_at per visitor.
     *
     * @return list<array<string, mixed>>
     */
    public function activeVisitors(int $accountId, string $from, string $to): array
    {
        $statement = $this->pdo->prepare(
            <<<'SQL'
            WITH pv_agg AS (
                SELECT
                    visitor_id,
                    COUNT(id)        AS page_view_count,
                    MAX(occurred_at) AS last_seen_at
                FROM page_views
                WHERE occurred_at >= :from_date
                  AND occurred_at <= :to_date
                GROUP BY visitor_id
            ),
            ie_latest AS (
                SELECT ie.visitor_id, ie.email, ie.company
                FROM identity_events ie
                INNER JOIN (
                    SELECT visitor_id, MAX(occurred_at) AS max_at
                    FROM identity_events
                    GROUP BY visitor_id
                ) m ON m.visitor_id = ie.visitor_id AND m.max_at = ie.occurred_at
            )
            SELECT
                v.external_id AS visitor_id,
                ie.email,
                ie.company,
                pv.page_view_count,
                pv.last_seen_at,
                pv.page_view_count + (CASE WHEN ie.email IS NULL THEN 0 ELSE 10 END) AS engagement_score
            FROM visitors v
            INNER JOIN pv_agg pv ON pv.visitor_id = v.id
            LEFT JOIN ie_latest ie ON ie.visitor_id = v.id
            WHERE v.account_id = :account_id
            ORDER BY pv.last_seen_at DESC, engagement_score DESC
            SQL
        );

        $statement->execute([
            'account_id' => $accountId,
            'from_date' => $from . ' 00:00:00',
            'to_date' => $to . ' 23:59:59',
        ]);

        return $statement->fetchAll();
    }

    /**
     * Returns a paginated preview of visitors matching the given segment rules.
     *
     * Rules applied:
     * - visited_path:    visitor must have at least one page view on this path within the date range.
     * - min_page_views:  visitor must have at least this many total page views within the date range.
     * - identified_only: when true, only visitors with a known email address are returned.
     * - from / to:       inclusive date range (YYYY-MM-DD) applied to page_view.occurred_at.
     *
     * Query strategy — three CTEs to avoid row inflation:
     * - pv_agg:    aggregates page_views per visitor inside the date range, counting total views
     *              and visits to the target path. Using a CTE (rather than a direct JOIN) prevents
     *              the Cartesian product that would occur when identity_events are joined later.
     * - ie_latest: resolves each visitor's most recent identity event to obtain the current
     *              email/company. Using MAX(occurred_at) instead of MAX(email) avoids
     *              alphabetical ordering artifacts.
     * - matched:   joins visitors with the two aggregates and applies all rule filters.
     *
     * COUNT(*) OVER() is evaluated before LIMIT, so `total_count` always reflects the full
     * number of matching visitors regardless of the page size.
     *
     * Results are ordered by last_seen_at DESC, page_view_count DESC, visitor_id ASC.
     *
     * @param array{visited_path: string, min_page_views: int, identified_only: bool, from: string, to: string} $rules
     * @return array{count: int, visitors: list<array<string, mixed>>}
     */
    public function segmentPreview(int $accountId, array $rules, int $limit): array
    {
        $statement = $this->pdo->prepare(
            <<<'SQL'
            WITH pv_agg AS (
                SELECT
                    visitor_id,
                    COUNT(id)        AS page_view_count,
                    MAX(occurred_at) AS last_seen_at,
                    SUM(CASE WHEN path = :visited_path THEN 1 ELSE 0 END) AS path_visits
                FROM page_views
                WHERE occurred_at >= :from_date
                  AND occurred_at <= :to_date
                GROUP BY visitor_id
            ),
            ie_latest AS (
                SELECT ie.visitor_id, ie.email, ie.company
                FROM identity_events ie
                INNER JOIN (
                    SELECT visitor_id, MAX(occurred_at) AS max_at
                    FROM identity_events
                    GROUP BY visitor_id
                ) m ON m.visitor_id = ie.visitor_id AND m.max_at = ie.occurred_at
            ),
            matched AS (
                SELECT
                    v.external_id AS visitor_id,
                    ie.email,
                    ie.company,
                    pv.page_view_count,
                    pv.last_seen_at
                FROM visitors v
                INNER JOIN pv_agg pv ON pv.visitor_id = v.id
                LEFT JOIN ie_latest ie ON ie.visitor_id = v.id
                WHERE v.account_id = :account_id
                  AND pv.path_visits > 0
                  AND pv.page_view_count >= :min_page_views
                  AND (:identified_only = 0 OR ie.email IS NOT NULL)
            )
            SELECT *, COUNT(*) OVER() AS total_count
            FROM matched
            ORDER BY last_seen_at DESC, page_view_count DESC, visitor_id ASC
            LIMIT :limit
            SQL
        );

        $statement->bindValue('account_id', $accountId, PDO::PARAM_INT);
        $statement->bindValue('visited_path', $rules['visited_path']);
        $statement->bindValue('from_date', $rules['from'] . ' 00:00:00');
        $statement->bindValue('to_date', $rules['to'] . ' 23:59:59');
        $statement->bindValue('min_page_views', $rules['min_page_views'], PDO::PARAM_INT);
        $statement->bindValue('identified_only', $rules['identified_only'] ? 1 : 0, PDO::PARAM_INT);
        $statement->bindValue('limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        $rows = $statement->fetchAll();
        $count = (int) ($rows[0]['total_count'] ?? 0);

        $visitors = array_map(static function (array $row): array {
            unset($row['total_count']);
            return $row;
        }, $rows);

        return ['count' => $count, 'visitors' => $visitors];
    }
}

