document.addEventListener('DOMContentLoaded', () => {
    const scanner = document.querySelector('.arrival-scanner');
    const video = document.querySelector('#arrival-camera');
    const startButton = document.querySelector('#start-scanner');
    const stopButton = document.querySelector('#stop-scanner');
    const cameraMessage = document.querySelector('#camera-message');
    const resultPanel = document.querySelector('#scan-result');
    const manualTokenForm = document.querySelector('#manual-token-form');

    if (!(scanner instanceof HTMLElement)
        || !(video instanceof HTMLVideoElement)
        || !(startButton instanceof HTMLButtonElement)
        || !(stopButton instanceof HTMLButtonElement)
        || !(cameraMessage instanceof HTMLElement)
        || !(resultPanel instanceof HTMLElement)
        || !(manualTokenForm instanceof HTMLFormElement)) {
        return;
    }

    const endpoint = scanner.dataset.scanEndpoint ?? '';
    const csrfToken = scanner.dataset.csrf ?? '';
    let cameraStream = null;
    let detector = null;
    let scanning = false;
    let animationFrame = 0;

    const showMessage = (message) => {
        cameraMessage.textContent = message;
    };

    const stopCamera = () => {
        scanning = false;
        if (animationFrame !== 0) {
            cancelAnimationFrame(animationFrame);
            animationFrame = 0;
        }
        cameraStream?.getTracks().forEach((track) => track.stop());
        cameraStream = null;
        video.srcObject = null;
        startButton.disabled = typeof window.BarcodeDetector !== 'function';
        stopButton.disabled = true;
    };

    const showResult = (payload, isError) => {
        resultPanel.replaceChildren();
        resultPanel.classList.toggle('arrival-result-error', isError);
        resultPanel.classList.toggle('arrival-result-success', !isError);

        const message = document.createElement('strong');
        message.textContent = payload.message ?? 'Tidak ada informasi hasil.';
        resultPanel.append(message);

        if (payload.student) {
            const student = document.createElement('p');
            student.textContent = `${payload.student.name} · ${payload.student.class}`;
            resultPanel.append(student);
        }

        if (payload.attendance) {
            const detail = document.createElement('p');
            const lateText = payload.attendance.minutes_late > 0
                ? ` · terlambat ${payload.attendance.minutes_late} menit`
                : '';
            detail.textContent = `${payload.attendance.date} ${payload.attendance.time} WIB · input ${payload.attendance.input_time} WIB · ${payload.attendance.status}${lateText} · ${payload.attendance.source}`;
            resultPanel.append(detail);
        }
    };

    const submitToken = async (token, source) => {
        const body = new URLSearchParams({
            operation: 'scan_token',
            csrf_token: csrfToken,
            token,
            source,
        });

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                },
                body,
            });
            const payload = await response.json();
            showResult(payload, !response.ok || payload.ok !== true);
        } catch (error) {
            showResult({
                message: 'Tidak dapat menghubungi server. Periksa koneksi, lalu gunakan pencatatan pemulihan bila sebelumnya dicatat offline.',
            }, true);
        }
    };

    const scanFrame = async () => {
        if (!scanning) {
            return;
        }

        try {
            if (video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA) {
                const detections = await detector.detect(video);
                const token = detections.find((detection) => detection.rawValue)?.rawValue;
                if (typeof token === 'string') {
                    stopCamera();
                    showMessage('QR terbaca. Token sedang diverifikasi oleh server.');
                    await submitToken(token, 'QR');
                    return;
                }
            }
        } catch (error) {
            stopCamera();
            showMessage('Pemindaian kamera gagal. Periksa izin kamera atau gunakan input token/manual.');
            return;
        }

        if (scanning) {
            animationFrame = requestAnimationFrame(scanFrame);
        }
    };

    if (typeof window.BarcodeDetector !== 'function') {
        startButton.disabled = true;
        showMessage('Pemindaian kamera QR tidak didukung browser ini. Gunakan input token manual atau pencatatan manual.');
    } else {
        detector = new window.BarcodeDetector({ formats: ['qr_code'] });
    }

    startButton.addEventListener('click', async () => {
        if (typeof window.BarcodeDetector !== 'function' || !navigator.mediaDevices?.getUserMedia) {
            showMessage('Kamera tidak tersedia pada browser/perangkat ini. Gunakan input token manual atau pencatatan manual.');
            return;
        }

        startButton.disabled = true;
        showMessage('Meminta izin kamera…');
        try {
            cameraStream = await navigator.mediaDevices.getUserMedia({
                audio: false,
                video: { facingMode: { ideal: 'environment' } },
            });
            video.srcObject = cameraStream;
            await video.play();
            scanning = true;
            stopButton.disabled = false;
            showMessage('Arahkan kamera ke QR Code siswa.');
            animationFrame = requestAnimationFrame(scanFrame);
        } catch (error) {
            stopCamera();
            showMessage('Kamera tidak dapat dibuka. Izinkan akses kamera atau gunakan input manual.');
        }
    });

    stopButton.addEventListener('click', () => {
        stopCamera();
        showMessage('Kamera dihentikan.');
    });

    manualTokenForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const formData = new FormData(manualTokenForm);
        const token = formData.get('token');
        if (typeof token !== 'string') {
            showResult({ message: 'Token manual tidak valid.' }, true);
            return;
        }

        await submitToken(token.trim(), 'Manual');
    });

    window.addEventListener('pagehide', stopCamera, { once: true });
});
