<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/src/bootstrap.php';

require_post();
// Chỉ thoát phần quản lý: vé khách vừa tra dùng chung phiên nên giữ nguyên.
unset($_SESSION['admin_id'], $_SESSION['csrf']);
session_regenerate_id(true);
flash('Đã đăng xuất.');
redirect('/admin/login.php');
