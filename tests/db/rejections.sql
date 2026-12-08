-- Constraint tests: the database must refuse bad data.
-- Run on a freshly seeded database (the tests use seed ids and shelf codes):
--   PowerShell: psql $env:DATABASE_URL -v ON_ERROR_STOP=1 -q -f tests/db/rejections.sql
--   bash:       psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -q -f tests/db/rejections.sql
-- Each test runs in its own transaction and is rolled back, so the data is unchanged.
-- Every test prints PASS; the first FAIL stops the run with a non-zero exit code.

\pset tuples_only on
\pset format unaligned
\set VERBOSITY terse

-- PASS only if the statement is refused by the expected constraint.
CREATE FUNCTION pg_temp.expect_rejected(label TEXT, stmt TEXT, expected TEXT) RETURNS TEXT
LANGUAGE plpgsql AS $$
DECLARE got TEXT;
BEGIN
    BEGIN
        EXECUTE stmt;
    EXCEPTION WHEN OTHERS THEN
        GET STACKED DIAGNOSTICS got = CONSTRAINT_NAME;
        IF got = expected THEN
            RETURN 'PASS  ' || label || '  (' || got || ')';
        END IF;
        RAISE EXCEPTION 'FAIL  %: refused by "%" instead of %', label, coalesce(nullif(got, ''), SQLERRM), expected;
    END;
    RAISE EXCEPTION 'FAIL  %: was accepted, expected % to refuse it', label, expected;
END $$;

-- PASS only if the statement is accepted and changes at least one row.
CREATE FUNCTION pg_temp.expect_accepted(label TEXT, stmt TEXT) RETURNS TEXT
LANGUAGE plpgsql AS $$
DECLARE n BIGINT;
BEGIN
    BEGIN
        EXECUTE stmt;
        GET DIAGNOSTICS n = ROW_COUNT;
    EXCEPTION WHEN OTHERS THEN
        RAISE EXCEPTION 'FAIL  %: refused (%)', label, SQLERRM;
    END;
    IF n = 0 THEN
        RAISE EXCEPTION 'FAIL  %: accepted, but no row was changed', label;
    END IF;
    RETURN 'PASS  ' || label;
END $$;

BEGIN;
SELECT pg_temp.expect_rejected('1. negative purchase price', $q$
    INSERT INTO items (buy_in_id, category_id, title, size, colour, condition, purchase_price, sale_price, photo_path, shelf_code)
    VALUES (1, 1, 'Test', 'M', 'black', 'good', -5.00, 10.00, 'x.jpg', 'E-01') $q$, 'items_purchase_price_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('2. sale price lower than purchase price', $q$
    INSERT INTO items (buy_in_id, category_id, title, size, colour, condition, purchase_price, sale_price, photo_path, shelf_code)
    VALUES (1, 1, 'Test', 'M', 'black', 'good', 20.00, 15.00, 'x.jpg', 'E-01') $q$, 'items_sale_not_below_purchase');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('3. unknown item status', $q$
    UPDATE items SET status = 'lost' WHERE id = 1 $q$, 'items_status_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('4. fitting room 4', $q$
    INSERT INTO tryon_requests (fitting_room) VALUES (4) $q$, 'tryon_requests_fitting_room_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('5. colour not on the list', $q$
    INSERT INTO items (buy_in_id, category_id, title, size, colour, condition, purchase_price, sale_price, photo_path, shelf_code)
    VALUES (1, 1, 'Test', 'M', 'purple', 'good', 5.00, 10.00, 'x.jpg', 'E-01') $q$, 'items_colour_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('6. store credit payout not cash x 1.2', $q$
    INSERT INTO buy_ins (staff_id, payout_type, cash_amount, payout_amount)
    VALUES (1, 'store_credit', 10.00, 10.00) $q$, 'buy_ins_payout_matches_type');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('7. shelf code taken by an unsold item', $q$
    INSERT INTO items (buy_in_id, category_id, title, size, colour, condition, purchase_price, sale_price, photo_path, shelf_code)
    VALUES (1, 1, 'Test', 'M', 'black', 'good', 5.00, 10.00, 'x.jpg', 'A-01') $q$, 'items_shelf_code_unsold');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('8. bad shelf code format', $q$
    INSERT INTO items (buy_in_id, category_id, title, size, colour, condition, purchase_price, sale_price, photo_path, shelf_code)
    VALUES (1, 1, 'Test', 'M', 'black', 'good', 5.00, 10.00, 'x.jpg', 'shelf 3') $q$, 'items_shelf_code_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('9. selling the same item twice', $q$
    INSERT INTO sales (item_id, request_id, price) VALUES (8, 1, 34.00) $q$, 'sales_item_id_key');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('10. sale for an item not in that request', $q$
    INSERT INTO sales (item_id, request_id, price) VALUES (1, 1, 18.00) $q$, 'sales_request_id_item_id_fkey');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('11. unknown request status', $q$
    UPDATE tryon_requests SET status = 'done' WHERE id = 7 $q$, 'tryon_requests_status_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('12. request ready without a ready time', $q$
    UPDATE tryon_requests SET status = 'ready' WHERE id = 7 $q$, 'tryon_ready_at_matches_status');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('13. unknown request-item outcome', $q$
    UPDATE request_items SET outcome = 'maybe', outcome_at = now() WHERE request_id = 5 AND item_id = 14 $q$, 'request_items_outcome_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('14. size not on the list', $q$
    UPDATE items SET size = 'XXXL' WHERE id = 1 $q$, 'items_size_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('15. buy-in that does not exist', $q$
    INSERT INTO items (buy_in_id, category_id, title, size, colour, condition, purchase_price, sale_price, photo_path, shelf_code)
    VALUES (999, 1, 'Test', 'M', 'black', 'good', 5.00, 10.00, 'x.jpg', 'E-01') $q$, 'items_buy_in_id_fkey');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('16. duplicate staff email', $q$
    INSERT INTO staff_users (email, password_hash, name)
    VALUES ('staff@backroom.test', 'x', 'Copy') $q$, 'staff_users_email_key');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('17. item without a photo', $q$
    INSERT INTO items (buy_in_id, category_id, title, size, colour, condition, purchase_price, sale_price, shelf_code)
    VALUES (1, 1, 'Test', 'M', 'black', 'good', 5.00, 10.00, 'E-01') $q$, 'items_one_photo');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('18. photo wider than 1200px', $q$
    INSERT INTO photos (mime_type, data, width, height) VALUES ('image/jpeg', '\xffd8'::bytea, 1600, 900) $q$, 'photos_width_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('19. photo that is not a JPEG', $q$
    INSERT INTO photos (mime_type, data, width, height) VALUES ('image/png', '\x89504e47'::bytea, 100, 100) $q$, 'photos_mime_type_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('20. outcome without the time it was decided', $q$
    UPDATE request_items SET outcome = 'sold' WHERE outcome IS NULL $q$, 'request_items_outcome_at_matches');
ROLLBACK;

BEGIN;
-- Self-contained: makes its own staff user, category, buy-in and sold item on a shelf
-- code that no unsold item uses, so it passes whatever data is in the database.
WITH staff AS (
    INSERT INTO staff_users (email, password_hash, name)
    VALUES ('rejections-test@backroom.test', 'x', 'Rejections test') RETURNING id
), buy_in AS (
    INSERT INTO buy_ins (staff_id, payout_type, cash_amount, payout_amount)
    SELECT id, 'cash', 5.00, 5.00 FROM staff RETURNING id
), category AS (
    INSERT INTO categories (name) VALUES ('Rejections test category') RETURNING id
), free_code AS (
    SELECT code
    FROM (SELECT chr(65 + rack) || '-' || lpad(spot::text, 2, '0') AS code, rack, spot
          FROM generate_series(0, 25) AS rack, generate_series(1, 99) AS spot) AS all_codes
    WHERE code NOT IN (SELECT shelf_code FROM items WHERE status <> 'sold')
    ORDER BY rack DESC, spot DESC
    LIMIT 1
)
INSERT INTO items (buy_in_id, category_id, title, size, colour, condition, purchase_price, sale_price, photo_path, shelf_code, status)
SELECT buy_in.id, category.id, 'Rejections test: sold item', 'M', 'black', 'good', 5.00, 10.00, 'x.jpg', free_code.code, 'sold'
FROM buy_in, category, free_code;

SELECT pg_temp.expect_accepted('21. reuse the shelf code of a sold item', $q$
    INSERT INTO items (buy_in_id, category_id, title, size, colour, condition, purchase_price, sale_price, photo_path, shelf_code)
    SELECT buy_in_id, category_id, 'Rejections test: new item', 'M', 'black', 'good', 5.00, 10.00, 'x.jpg', shelf_code
    FROM items WHERE title = 'Rejections test: sold item' $q$);
ROLLBACK;

-- Assignment 3: repair orders (R2).
BEGIN;
SELECT pg_temp.expect_accepted('22. an item can be in repair', $q$
    UPDATE items SET status = 'in_repair' WHERE id = 1 $q$);
ROLLBACK;

BEGIN;
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900001', 1);
SELECT pg_temp.expect_rejected('23. a second open repair order for the same item', $q$
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900002', 1) $q$, 'repair_orders_one_open');
ROLLBACK;

BEGIN;
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900001', 1);
SELECT pg_temp.expect_rejected('24. the same atelier order twice', $q$
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (2, 'WO-900001', 1) $q$, 'repair_orders_orderly_number_key');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('25. an order number not like WO-123', $q$
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (2, '900002', 1) $q$, 'repair_orders_orderly_number_check');
ROLLBACK;

BEGIN;
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900001', 1);
SELECT pg_temp.expect_rejected('26. an unknown atelier status', $q$
    UPDATE repair_orders SET status_copy = 'lost' WHERE orderly_number = 'WO-900001' $q$, 'repair_orders_status_copy_check');
ROLLBACK;

BEGIN;
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900001', 1);
SELECT pg_temp.expect_rejected('27. back from the atelier without a repair cost', $q$
    UPDATE repair_orders SET status_copy = 'invoiced', returned_at = now() WHERE orderly_number = 'WO-900001' $q$, 'repair_orders_cost_when_returned');
ROLLBACK;

BEGIN;
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900001', 1);
SELECT pg_temp.expect_rejected('28. back from the atelier while still being repaired', $q$
    UPDATE repair_orders SET status_copy = 'in_progress', repair_cost = 0, returned_at = now() WHERE orderly_number = 'WO-900001' $q$, 'repair_orders_returned_when_done');
ROLLBACK;

BEGIN;
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900001', 1);
SELECT pg_temp.expect_rejected('29. a negative repair cost', $q$
    UPDATE repair_orders SET status_copy = 'invoiced', repair_cost = -1, returned_at = now() WHERE orderly_number = 'WO-900001' $q$, 'repair_orders_repair_cost_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('30. a defect note over 500 characters', $q$
    INSERT INTO repair_orders (item_id, orderly_number, sent_by, defect_note) VALUES (2, 'WO-900002', 1, repeat('a', 501)) $q$, 'repair_orders_defect_note_check');
ROLLBACK;

BEGIN;
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900001', 1);
SELECT pg_temp.expect_rejected('31. back before it was sent', $q$
    UPDATE repair_orders SET status_copy = 'invoiced', repair_cost = 0, returned_at = sent_at - interval '1 day' WHERE orderly_number = 'WO-900001' $q$, 'repair_orders_times_in_order');
ROLLBACK;

BEGIN;
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900001', 1);
UPDATE repair_orders SET status_copy = 'invoiced', repair_cost = 12.50, returned_at = now() WHERE orderly_number = 'WO-900001';
SELECT pg_temp.expect_accepted('32. a new repair order once the last one came back', $q$
    INSERT INTO repair_orders (item_id, orderly_number, sent_by) VALUES (1, 'WO-900002', 1) $q$);
ROLLBACK;

-- Assignment 3: the atelier's state (breaker, price list cache).
BEGIN;
SELECT pg_temp.expect_rejected('33. an unknown integration state', $q$
    INSERT INTO integration_state (name, value) VALUES ('anything', '{}') $q$, 'integration_state_name_check');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('34. an integration state that is not a JSON object', $q$
    INSERT INTO integration_state (name, value) VALUES ('atelier_breaker', '[1]') $q$, 'integration_state_value_check');
ROLLBACK;

-- Assignment 3: the contract's limits (Q3).
BEGIN;
SELECT pg_temp.expect_rejected('35. an item title over 200 characters', $q$
    UPDATE items SET title = repeat('t', 201) WHERE id = 1 $q$, 'items_title_length');
ROLLBACK;

BEGIN;
SELECT pg_temp.expect_rejected('36. a category name over 60 characters', $q$
    INSERT INTO categories (name) VALUES (repeat('c', 61)) $q$, 'categories_name_length');
ROLLBACK;

SELECT 'All constraint tests passed.';
