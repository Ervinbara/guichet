-- Vérité en base après la vente : tout doit concorder.
SELECT c.quota                                                        AS quota,
       c.reserved                                                     AS compteur,
       COALESCE(SUM(l.quantity), 0)                                   AS places_vendues,
       GREATEST(0, COALESCE(SUM(l.quantity), 0) - c.quota)            AS survente,
       COALESCE(SUM(l.quantity) FILTER (WHERE o.status = 'paid'), 0)  AS places_payees,
       (SELECT COUNT(*) FROM ticket)                                  AS billets_emis,
       COUNT(DISTINCT o.id)                                           AS commandes
FROM ticket_category c
LEFT JOIN order_line l ON l.category_id = c.id
LEFT JOIN customer_order o ON o.id = l.order_id
WHERE c.id = 1
GROUP BY c.id;
