-- Jeu de données du banc : une vente flash de :quota places.
TRUNCATE ticket, order_line, customer_order, ticket_category, event RESTART IDENTITY CASCADE;
INSERT INTO event (slug, name, venue, city, starts_at, description)
VALUES ('vente-flash', 'Vente flash', 'Salle virtuelle', 'Lyon', now() + interval '60 days', 'Banc de mesure'),
       ('concert-calme', 'Concert calme', 'Petite salle', 'Lyon', now() + interval '90 days', '');
UPDATE event SET waiting_room_enabled = (:'waiting_room' = 'on') WHERE id = 1;
INSERT INTO ticket_category (event_id, name, price_cents, quota, reserved)
VALUES (1, 'Fosse', 4500, :quota, 0), (2, 'Fosse', 2500, 300, 0);
ANALYZE;
