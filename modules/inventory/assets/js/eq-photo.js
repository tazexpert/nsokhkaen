/* ดูรูปครุภัณฑ์ขนาดใหญ่: คลิกปุ่มที่มี data-photo (eq_thumb) → แสดงรูปเต็มจอ · คลิกพื้นหลัง/Esc เพื่อปิด · ← → เลื่อนรูปในหน้า */
(() => {
  let box, img, cap, list = [], idx = 0;
  const show = i => {
    idx = (i + list.length) % list.length;
    const b = list[idx];
    img.src = b.dataset.photo;
    img.alt = cap.textContent = b.dataset.caption || '';
    box.querySelectorAll('.eq-lb-nav').forEach(n => n.hidden = list.length < 2);
  };
  const close = () => { box.classList.remove('open'); document.body.style.overflow = ''; };
  const build = () => {
    box = document.createElement('div');
    box.className = 'eq-lightbox';
    box.setAttribute('role', 'dialog');
    box.innerHTML = '<button type="button" class="eq-lb-close" aria-label="ปิด"><i class="bi bi-x-lg"></i></button>'
      + '<button type="button" class="eq-lb-nav prev" aria-label="รูปก่อนหน้า"><i class="bi bi-chevron-left"></i></button>'
      + '<figure><img alt=""><figcaption></figcaption></figure>'
      + '<button type="button" class="eq-lb-nav next" aria-label="รูปถัดไป"><i class="bi bi-chevron-right"></i></button>';
    document.body.appendChild(box);
    img = box.querySelector('img');
    cap = box.querySelector('figcaption');
    box.addEventListener('click', e => {
      if (e.target.closest('.prev')) show(idx - 1);
      else if (e.target.closest('.next')) show(idx + 1);
      else if (!e.target.closest('img')) close();
    });
  };
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-photo]');
    if (!b) return;
    e.preventDefault();
    if (!box) build();
    // รูปเดียวกันซ้ำหลายรายการ (รุ่นเดียวกัน) เลื่อนดูแค่ครั้งเดียว · รูปที่คลิกใช้คำบรรยายของรายการที่คลิก
    const seen = new Set();
    list = [...document.querySelectorAll('[data-photo]')].filter(x => x.offsetParent !== null && !seen.has(x.dataset.photo) && seen.add(x.dataset.photo));
    const i = list.findIndex(x => x.dataset.photo === b.dataset.photo);
    if (i < 0) list.unshift(b); else list[i] = b;
    show(Math.max(0, list.indexOf(b)));
    box.classList.add('open');
    document.body.style.overflow = 'hidden';
  });
  document.addEventListener('keydown', e => {
    if (!box || !box.classList.contains('open')) return;
    if (e.key === 'Escape') close();
    if (e.key === 'ArrowLeft') show(idx - 1);
    if (e.key === 'ArrowRight') show(idx + 1);
  });
})();
