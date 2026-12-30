# Airplane Ticket

[![Tests](https://github.com/CTTDuy/airplane-ticket/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/CTTDuy/airplane-ticket/actions/workflows/tests.yml?query=branch%3Amain)

*[English below](#english)*

Trang đặt vé máy bay thu gọn: tìm chuyến, chọn ghế trên sơ đồ, đặt vé, xem lại và hủy.

Đây là bài làm hồi sinh viên (CTTD, 2019), viết lại năm 2026. Bản cũ có một lỗi đáng nhớ: hai người đặt cùng một ghế thì cả hai đều được báo thành công. Bản này làm lại quanh đúng chỗ đó.

![Sơ đồ ghế, đang chọn ghế 9B và 9C](docs/so-do-ghe.png)

## Hai người đặt cùng một ghế

Cơ sở dữ liệu có một khóa duy nhất gồm chuyến bay, số ghế và vé còn hiệu lực:

```sql
UNIQUE KEY one_ticket_per_seat (flight_id, seat, held)
```

Hai người cùng bấm đặt ghế 12C thì chỉ một người được. Người sau nhận thông báo ghế đã có người. Nếu họ đặt nhiều ghế một lúc thì không ghế nào bị giữ dở.

Khi hủy vé, `held` chuyển thành `NULL`. Khóa duy nhất bỏ qua `NULL`, nên ghế trống lại để người khác đặt, còn vé cũ vẫn xem lại được.

Để cơ sở dữ liệu chặn thì chắc hơn chỉ kiểm bằng PHP: hai người có thể cùng kiểm, cùng thấy ghế trống, rồi cùng đặt.

Bộ kiểm tra có thử đúng chuyện này: 8 khách cùng lúc đặt một ghế, lặp lại 6 lượt. Rồi hai khách, ba khách đặt các cụm ghế chồng lên nhau, mỗi kiểu 10 lượt. Lượt nào cũng chỉ một người được, và người thua không giữ ghế nào.

Bản 2019 còn sai gì nữa: xem [So với bản 2019](docs/SO-VOI-BAN-2019.md).

## Làm được gì

![Trang chủ: ô tìm chuyến và bản đồ đường bay](docs/trang-chu.png)

Khách, không cần tài khoản:

- Tìm chuyến theo nơi đi, nơi đến và ngày, hoặc bấm nơi đi trên bản đồ.
- Chọn từ 1 đến 6 ghế trên sơ đồ 20 hàng. Ba hàng đầu là thương gia.
- Xem lại vé bằng mã đặt chỗ và số điện thoại.
- Hủy vé, muộn nhất 3 giờ trước giờ bay.

Quản lý:

- Thêm, sửa, đóng, mở chuyến bay. Chuyến đã có người đặt thì chỉ sửa được giá, không xóa được.
- Tìm và hủy lượt đặt.
- Xem số vé và doanh thu hôm nay, 7 ngày, cùng số ghế đã bán của các chuyến sắp bay. Tính theo ngày đặt, không tính vé đã hủy.

Hãng bay, chuyến bay và hành khách trong dữ liệu mẫu đều là giả.

## Chạy thử

Cần có Docker. Mở terminal trong thư mục này rồi gõ:

```bash
docker compose up -d --build
```

Mở <http://127.0.0.1:8440>. Trang quản lý ở <http://127.0.0.1:8440/admin/>, tên `admin`, mật khẩu `demo-admin-2019`.

**Mật khẩu này ai cũng đọc được, nên chỉ dùng trên máy mình.** Đừng đưa thẳng trang này lên mạng.

Muốn thử xem lại vé thì dùng mã `DEMQ2345`, số điện thoại `0900000001`.

```bash
docker compose down       # dừng, dữ liệu vẫn còn
docker compose down -v    # dừng và xóa sạch dữ liệu
```

Chuyến bay mẫu có trong 45 ngày, tính từ hôm chạy lần đầu. Hết chuyến thì chạy `docker compose down -v` rồi bật lại.

## Chạy kiểm tra

Bật trang lên trước, rồi:

```bash
python3 tests/test_app.py
```

Có hơn 200 mục, chạy khoảng 30 đến 75 giây. Chỉ cần Python 3, không phải cài thêm gì.

Mỗi lần chạy để lại hơn chục chuyến thử đã đóng (mã bắt đầu bằng `ZT`) và một vé 1.000 đ. Muốn sạch lại thì chạy `docker compose down -v` rồi bật lại. Lệnh này xóa cả dữ liệu bạn đã nhập.

## Trong thư mục có gì

```
public/       các trang khách mở được
  admin/      trang quản lý
  assets/     CSS, JavaScript và phông chữ
src/          phần dùng chung: kết nối dữ liệu, chuyến bay, ghế, khung trang
database/     tạo bảng và dữ liệu mẫu
docker/       cấu hình máy chủ
tests/        bài kiểm tra tự động
docs/         so sánh với bản 2019 và ảnh chụp màn hình
```

Viết bằng PHP thuần và MariaDB, không dùng framework. Phông chữ Archivo, giấy phép [OFL](public/assets/fonts/OFL-Archivo.txt). Hình nước Việt Nam vẽ từ dữ liệu [Natural Earth](https://www.naturalearthdata.com/) (phạm vi công cộng); các đảo Hoàng Sa và Trường Sa được chấm thêm theo tọa độ, vẽ to hơn thật.

## Chưa làm

- Trả tiền. Đặt xong là có vé.
- Vé khứ hồi và chuyến nối.
- Tài khoản cho khách.
- Gửi vé qua email.
- Giới hạn số lần đăng nhập sai. Người lạ có thể thử mật khẩu mãi, nên đừng đưa thẳng lên mạng.
- Giới hạn số lượt đặt. Trang không thu tiền, nên một người có thể giữ hết ghế của một chuyến.
- Báo khi hai quản lý cùng sửa giá một chuyến. Hiện người lưu sau đè lên người trước.
- HTTPS. Muốn đưa lên mạng thật thì phải chạy HTTPS và bật cờ `Secure` cho cookie phiên.

---

## English

A small flight booking site: search for a flight, pick seats on a map, book, look up your ticket and cancel it.

I first made this as a student (CTTD, 2019) and rewrote it in 2026. The old version had a bug worth remembering: if two people booked the same seat, both were told it worked. This version is built around fixing that. The site and the [comparison with the 2019 version](docs/SO-VOI-BAN-2019.md) are in Vietnamese.

### Two people, one seat

The database has a unique key on the flight, the seat and whether the ticket is still valid:

```sql
UNIQUE KEY one_ticket_per_seat (flight_id, seat, held)
```

If two people book seat 12C at the same moment, only one gets it. The other is told the seat is taken, and none of the other seats in their booking are kept.

Cancelling sets `held` to `NULL`. Unique keys ignore `NULL`, so the seat opens up again while the old ticket stays on record.

Checking in PHP alone isn't enough: two people can both check, both see a free seat, and both book it.

The tests cover this: 8 customers booking one seat at the same moment, 6 rounds. Then two or three customers booking overlapping groups of seats, 10 rounds of each kind. Every round has exactly one winner, and the others hold no seats.

### What it does

Customers, without an account:

- search by origin, destination and date, or click a departure city on the map
- pick 1 to 6 seats on a 20-row map, with business class in the first three rows
- look up a ticket with the booking code and phone number
- cancel up to 3 hours before departure

Admins:

- add, edit, close and reopen flights. Once a flight has bookings, only its price can be edited, and it can't be deleted
- find and cancel bookings
- see tickets sold and revenue for today and the last 7 days, by booking date and without cancelled tickets, plus seats filled on upcoming flights

The airline, flights and passengers in the sample data are made up.

### Run it

You need Docker. In this folder:

```bash
docker compose up -d --build
```

Open <http://127.0.0.1:8440>. The admin side is at <http://127.0.0.1:8440/admin/>, username `admin`, password `demo-admin-2019`.

**Anyone can read this password, so use it only on your own machine.** Don't put this site online as it is.

To try looking up a ticket, use code `DEMQ2345` and phone number `0900000001`.

```bash
docker compose down       # stop, keep the data
docker compose down -v    # stop and delete all data
```

Sample flights cover 45 days from the first run. When they run out, run `docker compose down -v` and start again.

### Run the tests

With the site running:

```bash
python3 tests/test_app.py
```

There are over 200 checks and they take about 30 to 75 seconds. Python 3 is all you need.

Each run leaves a dozen or so closed test flights (codes starting with `ZT`) and one 1,000 đ ticket. To start clean, run `docker compose down -v` and start the site again. This also deletes anything you entered yourself.

### Not done

- Payment. Booking gives you a ticket straight away.
- Return and connecting flights.
- Customer accounts.
- Tickets by email.
- A limit on failed logins. Anyone could keep guessing passwords, so don't put the site online as it is.
- A limit on bookings. The site takes no payment, so one person could hold every seat on a flight.
- A warning when two admins edit the same flight's price. The last one to save overwrites the other.
- HTTPS. A real deployment needs HTTPS and the `Secure` flag on the session cookie.

Built with plain PHP and MariaDB, no framework. The Archivo font is under the [OFL](public/assets/fonts/OFL-Archivo.txt). The outline of Vietnam comes from [Natural Earth](https://www.naturalearthdata.com/) data (public domain). The Hoàng Sa (Paracel) and Trường Sa (Spratly) islands are added from their coordinates and drawn larger than scale.
