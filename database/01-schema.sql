SET NAMES utf8mb4;

CREATE TABLE admins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(40) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE flights (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(8) NOT NULL,
  origin CHAR(3) NOT NULL,
  destination CHAR(3) NOT NULL,
  departs_at DATETIME NOT NULL,
  arrives_at DATETIME NOT NULL,
  price_economy INT UNSIGNED NOT NULL,
  price_business INT UNSIGNED NOT NULL,
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  UNIQUE KEY one_code_per_time (code, departs_at),
  KEY by_route (origin, destination, departs_at),
  CHECK (origin <> destination),
  CHECK (arrives_at > departs_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bookings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code CHAR(8) NOT NULL UNIQUE,
  flight_id INT UNSIGNED NOT NULL,
  contact_name VARCHAR(80) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  email VARCHAR(120) NOT NULL DEFAULT '',
  total INT UNSIGNED NOT NULL,
  status ENUM('booked','cancelled') NOT NULL DEFAULT 'booked',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  cancelled_at DATETIME NULL,
  FOREIGN KEY (flight_id) REFERENCES flights (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- held = 1 khi vé còn hiệu lực, NULL khi đã hủy. Khóa duy nhất bỏ qua NULL,
-- nên mỗi ghế của một chuyến chỉ có một vé còn hiệu lực, mà vé đã hủy vẫn còn để xem lại.
CREATE TABLE tickets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  booking_id INT UNSIGNED NOT NULL,
  flight_id INT UNSIGNED NOT NULL,
  seat VARCHAR(3) NOT NULL,
  held TINYINT UNSIGNED NULL DEFAULT 1,
  passenger_name VARCHAR(80) NOT NULL,
  price INT UNSIGNED NOT NULL,
  UNIQUE KEY one_ticket_per_seat (flight_id, seat, held),
  CHECK (held = 1),
  FOREIGN KEY (booking_id) REFERENCES bookings (id),
  FOREIGN KEY (flight_id) REFERENCES flights (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
