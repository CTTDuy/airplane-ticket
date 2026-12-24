<?php
require __DIR__ . '/../src/bootstrap.php';
require_post();

$booking = my_booking(strtoupper(input('code'))) ?? fail(404, 'Không tìm thấy vé này. Hãy tra lại bằng mã và số điện thoại.');
$to = '/ticket.php?code=' . $booking['code'];
if ($booking['status'] === 'cancelled') { flash('Vé này đã hủy từ trước.'); redirect($to); }
if (!can_cancel($booking)) { flash('Vé chỉ hủy được trước giờ bay ít nhất ' . CANCEL_HOURS . ' tiếng.', 'error'); redirect($to); }
cancel_booking((int) $booking['id']);
flash('Đã hủy vé. Ghế của bạn được mở lại cho người khác.');
redirect($to);
