SET NAMES utf8mb4;
-- Dữ liệu mẫu, tất cả đều là giả. Ngày bay tính từ hôm cài: 45 ngày, mỗi chặng một chuyến đi và một chuyến về mỗi ngày.
INSERT INTO admins (username, password_hash) VALUES ('admin', '$2y$10$6MmO8PkD1Qpny9yV30TRYu42d7qMt5zV3dFz52M/wU4czrO/wVshO');

SET @today = DATE(UTC_TIMESTAMP() + INTERVAL 7 HOUR);

INSERT INTO flights (code, origin, destination, departs_at, arrives_at, price_economy, price_business)
SELECT r.code, r.origin, r.destination,
       @today + INTERVAL d.seq DAY + INTERVAL r.at MINUTE,
       @today + INTERVAL d.seq DAY + INTERVAL (r.at + r.minutes) MINUTE,
       r.price + IF(WEEKDAY(@today + INTERVAL d.seq DAY) >= 4, 200000, 0),
       (r.price + IF(WEEKDAY(@today + INTERVAL d.seq DAY) >= 4, 200000, 0)) * 3
FROM seq_0_to_44 d
CROSS JOIN (
  SELECT 'CTD101' AS code, 'SGN' AS origin, 'HAN' AS destination, 420 AS at, 130 AS minutes, 1490000 AS price
  UNION ALL SELECT 'CTD102', 'HAN', 'SGN', 1080, 130, 1490000
  UNION ALL SELECT 'CTD201', 'SGN', 'DAD', 510, 85, 990000
  UNION ALL SELECT 'CTD202', 'DAD', 'SGN', 1170, 85, 990000
  UNION ALL SELECT 'CTD301', 'HAN', 'DAD', 570, 80, 890000
  UNION ALL SELECT 'CTD302', 'DAD', 'HAN', 960, 80, 890000
  UNION ALL SELECT 'CTD401', 'SGN', 'PQC', 615, 60, 790000
  UNION ALL SELECT 'CTD402', 'PQC', 'SGN', 1020, 60, 790000
  UNION ALL SELECT 'CTD501', 'HAN', 'CXR', 690, 110, 1290000
  UNION ALL SELECT 'CTD502', 'CXR', 'HAN', 900, 110, 1290000
  UNION ALL SELECT 'CTD601', 'SGN', 'DLI', 780, 55, 690000
  UNION ALL SELECT 'CTD602', 'DLI', 'SGN', 930, 55, 690000
  UNION ALL SELECT 'CTD701', 'SGN', 'HUI', 390, 85, 950000
  UNION ALL SELECT 'CTD702', 'HUI', 'SGN', 1110, 85, 950000
  UNION ALL SELECT 'CTD801', 'SGN', 'HPH', 480, 125, 1390000
  UNION ALL SELECT 'CTD802', 'HPH', 'SGN', 1140, 125, 1390000
) r;

-- Vài lượt đặt để sơ đồ ghế và trang quản lý không trống.
INSERT INTO bookings (code, flight_id, contact_name, phone, email, total)
SELECT b.code, f.id, b.name, b.phone, 'khach@example.com', 0
FROM (
  SELECT 'DEMQ2345' AS code, 'CTD101' AS flight, 1 AS day, 'Nguyễn Văn Mẫu' AS name, '0900000001' AS phone
  UNION ALL SELECT 'DEMQ2346', 'CTD101', 1, 'Trần Thị Thử', '0900000002'
  UNION ALL SELECT 'DEMQ2347', 'CTD201', 2, 'Lê Văn Mẫu', '0900000003'
) b JOIN flights f ON f.code = b.flight AND DATE(f.departs_at) = @today + INTERVAL b.day DAY;

INSERT INTO tickets (booking_id, flight_id, seat, passenger_name, price)
SELECT b.id, b.flight_id, s.seat, s.name, IF(CAST(REGEXP_SUBSTR(s.seat, '^[0-9]+') AS UNSIGNED) <= 3, f.price_business, f.price_economy)
FROM (
  SELECT 'DEMQ2345' AS code, '2A' AS seat, 'Nguyễn Văn Mẫu' AS name
  UNION ALL SELECT 'DEMQ2345', '2B', 'Phạm Thị Mẫu'
  UNION ALL SELECT 'DEMQ2346', '7D', 'Trần Thị Thử'
  UNION ALL SELECT 'DEMQ2346', '7E', 'Trần Văn Thử'
  UNION ALL SELECT 'DEMQ2346', '7F', 'Trần Bé Thử'
  UNION ALL SELECT 'DEMQ2347', '12C', 'Lê Văn Mẫu'
) s JOIN bookings b ON b.code = s.code JOIN flights f ON f.id = b.flight_id;

UPDATE bookings b SET total = (SELECT SUM(price) FROM tickets t WHERE t.booking_id = b.id);
