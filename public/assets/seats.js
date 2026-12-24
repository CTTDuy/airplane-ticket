// Chỉ để tiện: cộng tiền và chặn chọn quá số ghế. Máy chủ vẫn tự kiểm tra lại hết.
const form = document.getElementById('seat-form');
const total = document.getElementById('seat-total');
const boxes = [...form.querySelectorAll('input[type=checkbox]:not(:disabled)')];
const max = Number(form.dataset.max);
const hint = total.textContent;

function update() {
  const picked = boxes.filter((b) => b.checked);
  boxes.forEach((b) => { b.disabled = !b.checked && picked.length >= max; });
  const sum = picked.reduce((n, b) => n + Number(b.dataset.price), 0);
  total.textContent = picked.length
    ? `Ghế ${picked.map((b) => b.value).join(', ')}: ${sum.toLocaleString('vi-VN')} đ`
    : hint;
}

form.addEventListener('change', update);
// Bấm nút Quay lại thì trình duyệt có thể tự điền lại ghế cũ.
window.addEventListener('pageshow', update);
