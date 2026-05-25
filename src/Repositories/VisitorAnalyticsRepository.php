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
     * page_views and identity_events were joined directly, producing N×M rows per visitor. Each table is now aggregated independently in its own CTE before joining to visitors.
     *
     * 2. Date filter operator precedence → filter inside the CTE
     * The original AND … OR … evaluated as (account_id = X AND from_date) OR to_date, leaking rows from other accounts. The date range is now an explicit >= :from_date AND <= :to_date inside pv_agg, and the outer WHERE only filters account_id.
     *
     * 3. Wrong email selection → latest by occurred_at
     * MAX(email) picked alphabetically ('ana@…' over 'ana.silva@…'). The ie_latest CTE now picks the identity event with the highest occurred_at per visitor.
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
}

