<?php
declare(strict_types=1);
// Chuyến bay, sơ đồ ghế, đặt vé và hủy vé.

const AIRPORTS = [
    'SGN' => 'TP. Hồ Chí Minh', 'HAN' => 'Hà Nội', 'DAD' => 'Đà Nẵng', 'PQC' => 'Phú Quốc',
    'CXR' => 'Nha Trang', 'DLI' => 'Đà Lạt', 'HUI' => 'Huế', 'HPH' => 'Hải Phòng',
];
const ROWS = 20;
const BUSINESS_ROWS = 3;
const SEAT_LETTERS = ['A', 'B', 'C', 'D', 'E', 'F'];
const MAX_SEATS = 6;
const CANCEL_HOURS = 3;
const FLIGHT_STATUS = ['open' => 'Đang bán', 'closed' => 'Ngừng bán'];
const BOOKING_STATUS = ['booked' => 'Đã đặt', 'cancelled' => 'Đã hủy'];

/** Không đặt được vì có thứ vừa thay đổi: ghế vừa mất, giá vừa đổi, chuyến vừa đóng. */
class BookingConflict extends RuntimeException {}

function airport(string $code): string { return AIRPORTS[$code] ?? $code; }

function all_seats(): array
{
    $seats = [];
    for ($row = 1; $row <= ROWS; $row++) {
        foreach (SEAT_LETTERS as $letter) { $seats[] = $row . $letter; }
    }
    return $seats;
}

function seat_class(string $seat): string { return (int) $seat <= BUSINESS_ROWS ? 'business' : 'economy'; }
function seat_price(array $flight, string $seat): int { return (int) $flight['price_' . seat_class($seat)]; }
function seats_total(array $flight, array $seats): int { return array_sum(array_map(fn ($s) => seat_price($flight, $s), $seats)); }

function find_flight(int $id): ?array { return q('SELECT * FROM flights WHERE id = ?', [$id])->fetch() ?: null; }

/** Dấu của chuyến bay lúc khách xem. Giờ hay chặng đổi thì dấu đổi. */
function flight_mark(array $f): string
{
    return substr(hash('sha256', implode('|', [$f['code'], $f['origin'], $f['destination'], $f['departs_at'], $f['arrives_at']])), 0, 16);
}

function can_book(array $flight): bool { return $flight['status'] === 'open' && strtotime($flight['departs_at']) > time(); }

function can_cancel(array $booking): bool
{
    return $booking['status'] === 'booked' && strtotime($booking['departs_at']) - time() >= CANCEL_HOURS * 3600;
}

function taken_seats(int $flightId): array
{
    return q('SELECT seat FROM tickets WHERE flight_id = ? AND held = 1', [$flightId])->fetchAll(PDO::FETCH_COLUMN);
}

/** Đọc các ghế khách chọn: bỏ trùng, xếp theo thứ tự trên máy bay. Có ghế lạ thì trả về null. */
function read_seats(mixed $raw): ?array
{
    if (!is_array($raw)) { return []; }
    foreach ($raw as $s) {
        if (!is_string($s) || !in_array($s, all_seats(), true)) { return null; }
    }
    return array_values(array_filter(all_seats(), fn ($s) => in_array($s, $raw, true)));
}

/** Mã đặt chỗ ngẫu nhiên, bỏ các chữ dễ đọc nhầm (0/O, 1/I/L). */
function new_booking_code(): string
{
    $letters = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    $code = '';
    for ($i = 0; $i < 8; $i++) { $code .= $letters[random_int(0, strlen($letters) - 1)]; }
    return $code;
}

/**
 * Đặt các ghế trong một giao dịch: được hết hoặc không được ghế nào.
 * $passengers là [ghế => tên]. Trả về mã đặt chỗ.
 */
function book_seats(int $flightId, array $passengers, array $contact, int $expectedTotal, string $expectedFlight): string
{
    for ($try = 1; ; $try++) {
        db()->beginTransaction();
        try {
            // Giữ dòng chuyến bay để giá, giờ bay và trạng thái không đổi giữa chừng. Khóa chia sẻ: khách khác vẫn đặt song song.
            $flight = q('SELECT * FROM flights WHERE id = ? LOCK IN SHARE MODE', [$flightId])->fetch();
            if (!$flight || !can_book($flight)) { throw new BookingConflict('Chuyến này không còn nhận đặt chỗ. Bạn chọn chuyến khác nhé.'); }
            if (flight_mark($flight) !== $expectedFlight) { throw new BookingConflict('Chuyến bay vừa đổi giờ hoặc đổi chặng. Bạn xem lại rồi đặt nhé.'); }
            $total = seats_total($flight, array_keys($passengers));
            if ($total !== $expectedTotal) { throw new BookingConflict('Giá vé vừa thay đổi. Bạn xem lại giá mới rồi đặt nhé.'); }

            $code = new_booking_code();
            q('INSERT INTO bookings (code, flight_id, contact_name, phone, email, total) VALUES (?, ?, ?, ?, ?, ?)',
                [$code, $flightId, $contact['name'], $contact['phone'], $contact['email'], $total]);
            $bookingId = (int) db()->lastInsertId();
            foreach ($passengers as $seat => $name) {
                q('INSERT INTO tickets (booking_id, flight_id, seat, passenger_name, price) VALUES (?, ?, ?, ?, ?)',
                    [$bookingId, $flightId, $seat, $name, seat_price($flight, $seat)]);
            }
            db()->commit();
            return $code;
        } catch (Throwable $ex) {
            if (db()->inTransaction()) { db()->rollBack(); }
            $error = $ex instanceof PDOException ? ($ex->errorInfo[1] ?? 0) : 0;
            // 1062: khóa one_ticket_per_seat từ chối, tức là người khác vừa lấy ghế.
            if ($error === 1062 && str_contains($ex->getMessage(), 'one_ticket_per_seat')) {
                throw new BookingConflict('Có ghế vừa được người khác đặt. Bạn chọn ghế khác nhé.');
            }
            // 1213, 1205: hai lượt đặt chờ nhau; 1062 còn lại: trùng mã đặt chỗ. Làm lại từ đầu.
            if (!in_array($error, [1213, 1205, 1062], true) || $try >= 5) { throw $ex; }
            usleep(random_int(5, 40) * 1000);
        }
    }
}

/** Hủy cả lượt đặt và trả ghế. Trả về false nếu lượt này đã hủy từ trước. */
function cancel_booking(int $bookingId): bool
{
    db()->beginTransaction();
    try {
        $done = q("UPDATE bookings SET status = 'cancelled', cancelled_at = NOW() WHERE id = ? AND status = 'booked'", [$bookingId])->rowCount() === 1;
        if ($done) { q('UPDATE tickets SET held = NULL WHERE booking_id = ?', [$bookingId]); }
        db()->commit();
        return $done;
    } catch (Throwable $ex) {
        if (db()->inTransaction()) { db()->rollBack(); }
        throw $ex;
    }
}

function find_booking(string $code): ?array
{
    return q('SELECT b.*, f.code AS flight_code, f.origin, f.destination, f.departs_at, f.arrives_at
              FROM bookings b JOIN flights f ON f.id = b.flight_id WHERE b.code = ?', [$code])->fetch() ?: null;
}

function digits(string $phone): string { return preg_replace('/\D/', '', $phone); }

/** Đưa số điện thoại về một dạng để lưu và so: +84 900 111 222 và 0900111222 là một số. */
function phone_number(string $phone): string
{
    $plus = str_starts_with($phone, '+');
    $d = digits($phone);
    if (str_starts_with($d, '84') && ($plus || strlen($d) === 11)) { return '0' . ltrim(substr($d, 2), '0'); }
    return ($plus ? '+' : '') . $d;
}

/** Giờ hạ cánh, ghi rõ khi sang ngày khác. */
function arrival(array $f): string
{
    $days = (int) (new DateTime(substr($f['departs_at'], 0, 10)))->diff(new DateTime(substr($f['arrives_at'], 0, 10)))->days;
    return date('H:i', strtotime($f['arrives_at'])) . ($days > 0 ? ' hôm sau' : '');
}

/** Khách chỉ mở được lượt đặt mà phiên này vừa đặt hoặc vừa tra đúng mã và số điện thoại. */
function remember_booking(string $code): void { $_SESSION['bookings'][$code] = true; }
function forget_booking(string $code): void { unset($_SESSION['bookings'][$code]); }

/** Phiên này có vừa đặt đúng các ghế này không? Dùng khi khách bấm "Đặt vé" hai lần. */
function my_booking_of(int $flightId, array $seats): ?array
{
    foreach (array_keys($_SESSION['bookings'] ?? []) as $code) {
        $b = find_booking((string) $code);
        if (!$b || $b['status'] !== 'booked' || (int) $b['flight_id'] !== $flightId) { continue; }
        $had = q('SELECT seat FROM tickets WHERE booking_id = ?', [$b['id']])->fetchAll(PDO::FETCH_COLUMN);
        if (count($had) === count($seats) && !array_diff($had, $seats)) { return $b; }
    }
    return null;
}

function my_booking(string $code): ?array { return isset($_SESSION['bookings'][$code]) ? find_booking($code) : null; }
