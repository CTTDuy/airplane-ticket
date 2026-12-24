<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/src/bootstrap.php';

require_admin();
const PER_PAGE = 20;

$find = mb_substr(input('q', $_GET), 0, 80);
$flightId = input_id('flight', $_GET);
// Mã chuyến sai thì báo lỗi, không lặng lẽ hiện vé của mọi chuyến: dễ hủy nhầm.
$flight = input('flight', $_GET) !== '' ? (find_flight($flightId) ?? fail(404, 'Không có chuyến bay này.')) : null;
$page = input_id('page', $_GET) ?: 1;
$url = fn (int $page): string => '/admin/bookings.php?' . http_build_query(array_filter(['q' => $find, 'flight' => $flightId ?: '', 'page' => $page > 1 ? $page : ''], fn ($v) => $v !== ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post();
    if (input('action') !== 'cancel') { fail(400, 'Yêu cầu không đúng.'); }
    $b = q('SELECT b.id, b.code, b.status, f.departs_at FROM bookings b JOIN flights f ON f.id = b.flight_id WHERE b.id = ?', [input_id('id')])->fetch();
    if (!$b) { fail(404, 'Không có lượt đặt này.'); }
    if ($b['status'] === 'booked' && strtotime($b['departs_at']) <= time()) {
        flash('Chuyến này đã bay nên không hủy vé được nữa.', 'error');
    } elseif (cancel_booking((int) $b['id'])) {
        flash('Đã hủy lượt đặt ' . $b['code'] . ' và mở lại ghế.');
    } else {
        flash('Lượt đặt ' . $b['code'] . ' đã hủy từ trước.', 'error');
    }
    redirect($url($page));
}

$where = [];
$params = [];
if ($flight) { $where[] = 'b.flight_id = ?'; $params[] = $flightId; }
if ($find !== '') {
    // % và _ trong ô tìm là chữ thường, không phải ký tự đại diện.
    $like = '%' . addcslashes($find, '%_\\') . '%';
    $or = ['b.code LIKE ?', 'b.contact_name LIKE ?', 'EXISTS (SELECT 1 FROM tickets p WHERE p.booking_id = b.id AND p.passenger_name LIKE ?)'];
    array_push($params, $like, $like, $like);
    // Số điện thoại: chỉ so chữ số, để "0900 000 001" và "0900000001" là một.
    if (preg_match('/^[0-9 +.-]+$/', $find) && digits($find) !== '') {
        $or[] = "REGEXP_REPLACE(b.phone, '[^0-9]', '') LIKE ?";
        $params[] = '%' . digits(phone_number($find)) . '%';
    }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
$sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$total = (int) q("SELECT COUNT(*) FROM bookings b$sqlWhere", $params)->fetchColumn();
$pages = max(1, (int) ceil($total / PER_PAGE));
$page = min($page, $pages);
$rows = q("SELECT b.*, f.code AS flight_code, f.origin, f.destination, f.departs_at FROM bookings b JOIN flights f ON f.id = b.flight_id$sqlWhere
    ORDER BY b.id DESC LIMIT " . PER_PAGE . ' OFFSET ' . ($page - 1) * PER_PAGE, $params)->fetchAll();
$tickets = [];
if ($rows) {
    $in = implode(',', array_fill(0, count($rows), '?'));
    foreach (q("SELECT * FROM tickets WHERE booking_id IN ($in) ORDER BY id", array_column($rows, 'id')) as $t) { $tickets[$t['booking_id']][] = $t; }
}
page_top('Vé đã đặt', 'admin');
?>
<main class="wrap">
    <h1>Vé đã đặt</h1>
    <?php if ($flight): ?>
        <p>Chuyến <span class="code"><?= e($flight['code']) ?></span>, <?= e(airport($flight['origin'])) ?> → <?= e(airport($flight['destination'])) ?>, <?= when($flight['departs_at']) ?>.
            Đã bán <?= count(taken_seats($flightId)) ?>/<?= count(all_seats()) ?> ghế. <a href="/admin/bookings.php">Xem mọi chuyến</a></p>
    <?php endif ?>
    <form method="get" action="/admin/bookings.php" class="search">
        <?php if ($flight): ?><input type="hidden" name="flight" value="<?= $flightId ?>"><?php endif ?>
        <label>Mã đặt chỗ, tên hoặc số điện thoại <input name="q" type="search" maxlength="80" value="<?= e($find) ?>"></label>
        <button class="btn">Tìm</button>
    </form>
    <?php if (!$rows): ?><p><?= $find === '' ? 'Chưa có lượt đặt nào.' : 'Không tìm thấy lượt đặt nào.' ?></p><?php else: ?>
    <p><?= $total ?> lượt đặt</p>
    <div class="table-scroll"><table class="list stack">
        <thead><tr><th>Mã đặt chỗ</th><th>Chuyến</th><th>Người liên hệ</th><th>Hành khách</th><th>Tổng tiền</th><th>Trạng thái</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $b): $list = $tickets[$b['id']] ?? [] ?>
            <tr<?= $b['status'] === 'cancelled' ? ' class="off"' : '' ?>>
                <td><span class="code"><?= e($b['code']) ?></span><br>Đặt <?= when($b['created_at']) ?></td>
                <td><span class="code"><?= e($b['flight_code']) ?></span> <?= e($b['origin']) ?> → <?= e($b['destination']) ?><br><?= when($b['departs_at']) ?></td>
                <td><?= e($b['contact_name']) ?><br><?= e($b['phone']) ?><?= $b['email'] !== '' ? '<br>' . e($b['email']) : '' ?></td>
                <td><?php foreach ($list as $t): ?><span class="code"><?= e($t['seat']) ?></span> <?= e($t['passenger_name']) ?><br><?php endforeach ?></td>
                <td class="nowrap"><?= money((int) $b['total']) ?></td>
                <td><span class="status status-<?= e($b['status']) ?>"><?= e(BOOKING_STATUS[$b['status']]) ?></span>
                    <?php if ($b['cancelled_at']): ?><br><?= when($b['cancelled_at']) ?><?php endif ?>
                    <?php if ($b['status'] === 'booked' && strtotime($b['departs_at']) > time()): ?>
                    <details class="confirm"><summary aria-label="Hủy lượt đặt <?= e($b['code']) ?>">Hủy vé</summary>
                        <form method="post" action="<?= e($url($page)) ?>"><?= csrf_field() ?>
                            <input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                            <button class="btn danger">Hủy <?= count($list) ?> ghế</button></form></details>
                    <?php endif ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
    <?php if ($pages > 1): ?><p class="pages">
        <?php if ($page > 1): ?><a href="<?= e($url($page - 1)) ?>">Trang trước</a><?php endif ?>
        Trang <?= $page ?> trên <?= $pages ?>
        <?php if ($page < $pages): ?><a href="<?= e($url($page + 1)) ?>">Trang sau</a><?php endif ?>
    </p><?php endif ?>
</main>
<?php page_bottom();
