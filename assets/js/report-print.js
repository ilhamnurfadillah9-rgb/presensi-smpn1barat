(() => {
    const printButton = document.getElementById('report-print-button');
    if (printButton) {
        printButton.addEventListener('click', () => {
            window.print();
        });
    }
})();
