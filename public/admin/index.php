<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/src/bootstrap.php';

require_admin();
// Kết nối CSDL đã đặt múi giờ +07:00 nên CURDATE() là ngày Việt Nam. Lượt đã hủy không được tính.
$sales = fn (int $daysBack): array => q("SELECT COALESCE(SUM(t.price), 0) AS money, COUNT(*) AS seats
    FROM tickets t JOIN bookings b ON b.id = t.booking_id
    WHERE b.status = 'booked' AND b.created_at >= CURDATE() - INTERVAL $daysBack DAY AND b.created_at < CURDATE() + INTERVAL 1 DAY")->fetch();
$today = $sales(0);
$week = $sales(6);
$flights = q('SELECT f.*, (SELECT COUNT(*) FROM tickets t WHERE t.flight_id = f.id AND t.held = 1) AS sold
    FROM flights f WHERE departs_at > NOW() ORDER BY departs_at, id LIMIT 10')->fetchAll();
$capacity = count(all_seats());
page_top('Tổng quan', 'admin');
?>
<main class="wrap">
    <h1>Tổng quan</h1>
    <div class="stats">
        <div class="stat"><strong><?= money((int) $today['money']) ?></strong><span>Doanh thu hôm nay</span></div>
        <div class="stat"><strong><?= (int) $today['seats'] ?></strong><span>Vé đặt hôm nay</span></div>
        <div class="stat"><strong><?= money((int) $week['money']) ?></strong><span>Doanh thu 7 ngày</span></div>
        <div class="stat"><strong><?= (int) $week['seats'] ?></strong><span>Vé đặt 7 ngày</span></div>
    </div>
    <p>Tính theo ngày đặt, 7 ngày gồm cả hôm nay, không tính vé đã hủy.</p>
    <h2>Chuyến sắp bay</h2>
    <?php if (!$flights): ?><p>Chưa có chuyến nào sắp bay. <a href="/admin/flights.php">Thêm chuyến</a></p><?php else: ?>
    <div class="table-scroll"><table class="list">
        <thead><tr><th>Chuyến</th><th>Cất cánh</th><th>Ghế đã bán</th><th>Bán vé</th></tr></thead>
        <tbody>
        <?php foreach ($flights as $f): ?>
            <tr>
                <td><span class="code"><?= e($f['code']) ?></span><br><?= e($f['origin']) ?> → <?= e($f['destination']) ?></td>
                <td class="nowrap"><?= when($f['departs_at']) ?></td>
                <td><a href="/admin/bookings.php?flight=<?= (int) $f['id'] ?>"><?= (int) $f['sold'] ?>/<?= $capacity ?></a><progress max="<?= $capacity ?>" value="<?= (int) $f['sold'] ?>" aria-hidden="true"></progress></td>
                <td><span class="status status-<?= e($f['status']) ?>"><?= e(FLIGHT_STATUS[$f['status']]) ?></span></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <p><a href="/admin/flights.php">Xem tất cả chuyến bay</a></p>
    <?php endif ?>
</main>
<?php page_bottom();
