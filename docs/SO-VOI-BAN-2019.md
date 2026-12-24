# So với bản 2019

Bản cũ đi được từ đầu tới cuối: tìm chuyến, chọn ghế, xem lại, đặt vé. Bấm thử một mình thì ổn. Lỗi nặng nhất chỉ hiện ra khi có hai người cùng đặt.

## Lỗi đáng nhớ nhất: một ghế, hai vé

Bản cũ đặt vé theo hai bước: ghi thông tin vé, rồi đánh dấu ghế là "Booked". Không bước nào hỏi lại xem ghế còn trống không.

1. An và Bình cùng mở sơ đồ, cùng thấy ghế 12C trống.
2. An đặt. Vé được ghi, ghế được đánh dấu.
3. Bình vẫn đang mở trang cũ, bấm đặt. Vé thứ hai được ghi, ghế được đánh dấu thêm lần nữa.
4. Cả hai đều thấy "Chúc mừng bạn đã đặt vé thành công".

Sơ đồ có tô xám ghế đã đặt, nhưng chỉ đúng lúc trang vừa mở. Sau đó thì không ai canh.

Bây giờ cơ sở dữ liệu canh. Mỗi ghế của một chuyến chỉ có một vé còn hiệu lực, vé thứ hai không ghi vào được. Bình được báo ghế đã có người và chọn ghế khác.

## Những chỗ khác

| Hồi đó | Bây giờ | Vì sao |
|---|---|---|
| Mỗi chuyến bay có một bảng ghế riêng: 30 chuyến là 30 bảng. Thêm chuyến là tạo thêm bảng và chép vào 120 dòng ghế. | Bốn bảng cho tất cả. Chỉ lưu vé đã đặt, ghế trống thì tự suy ra. | Muốn đếm vé của mọi chuyến mà phải mở từng bảng thì không làm nổi. |
| Giá lưu dạng chữ, kiểu "50.000". | Giá là số. | Chữ thì không cộng được, nên không tính được doanh thu. |
| Giá vé lấy từ form khách gửi lên. | Giá đọc từ cơ sở dữ liệu. Giá vừa đổi thì khách được xem lại trước khi đặt. | Ô "chỉ đọc" trên trang vẫn sửa được. |
| Tích được nhiều ghế, nhưng chỉ ghế cuối được đặt. | Chọn được 1 đến 6 ghế, mỗi ghế một tên hành khách. | Trang cho tích thì khách tưởng là được. |
| Không hủy được vé. | Hủy được tới 3 giờ trước giờ bay, ghế trống lại. | Người ta đổi ý là chuyện thường. |
| Khách đăng nhập thì tên được ghi vào cookie, trang tin luôn cookie đó. | Không cần tài khoản. Xem vé phải có cả mã đặt chỗ và số điện thoại. | Sửa cookie thành tên người khác là xem được thông tin của họ. |
| Các trang danh sách của quản lý có khóa. Các trang xử lý thêm, xóa phía sau thì không. | Trang quản lý nào cũng kiểm đăng nhập trước. | Biết địa chỉ là xóa được chuyến bay mà không cần đăng nhập. |
| Mật khẩu lưu nguyên chữ, hiện cả trong danh sách khách. | Chỉ còn tài khoản quản lý, mật khẩu lưu dạng băm. | Lộ một lần là lộ luôn mật khẩu người ta dùng ở nơi khác. |
| Ghép thẳng chữ người dùng gửi vào câu SQL, có chỗ ghép cả tên bảng lấy từ cookie. | Câu SQL và dữ liệu gửi riêng. | Gõ khéo một chút là đổi được cả câu lệnh. |

## Ba điều rút ra

1. **Thử với hai người.** Mở hai cửa sổ, cùng chọn một ghế, bấm đặt lần lượt. Lỗi nặng nhất của bản cũ lộ ra ngay.
2. **Luật quan trọng thì để cơ sở dữ liệu giữ.** Mã PHP có thể quên kiểm ở một trang nào đó. Khóa duy nhất thì không quên.
3. **Thấy mình tạo bảng thứ hai giống hệt bảng thứ nhất thì dừng lại.** Thứ khác nhau giữa các chuyến là một cột, không phải một bảng.

## Bỏ đi và giữ lại

Bỏ: tài khoản khách, trang điểm đến, tin tức, dịch vụ, liên hệ và toàn bộ ảnh cũ. Chúng không giúp gì cho việc đặt vé.

Giữ: sơ đồ 20 hàng, mỗi hàng 6 ghế, ba hàng đầu là thương gia, và thứ tự các bước đặt vé.
