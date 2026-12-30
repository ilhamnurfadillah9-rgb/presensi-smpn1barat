document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.qr-code[data-qr-value]').forEach((container) => {
        if (!(container instanceof HTMLElement)) {
            return;
        }

        const token = container.dataset.qrValue ?? '';
        if (!/^[a-f0-9]{64}$/.test(token)) {
            container.textContent = 'Token QR tidak valid.';
            container.setAttribute('role', 'alert');
            return;
        }

        const code = qrcode(0, 'M');
        code.addData(token, 'Byte');
        code.make();
        container.innerHTML = code.createSvgTag({
            cellSize: 5,
            margin: 4,
            scalable: true,
            alt: 'QR Code presensi',
        });
    });

    document.querySelectorAll('[data-print-qr]').forEach((button) => {
        button.addEventListener('click', () => window.print());
    });
});
