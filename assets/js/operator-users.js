document.addEventListener('DOMContentLoaded', () => {
    const roleSelect = document.querySelector('#account-role');
    const roleSections = document.querySelectorAll('[data-role-fields]');

    const updateRoleSections = () => {
        if (!(roleSelect instanceof HTMLSelectElement)) {
            return;
        }

        const selectedOption = roleSelect.selectedOptions[0];
        const selectedKind = selectedOption?.dataset.accountKind;

        roleSections.forEach((section) => {
            if (!(section instanceof HTMLFieldSetElement)) {
                return;
            }

            const isVisible = section.dataset.roleFields === selectedKind;
            section.hidden = !isVisible;
            section.disabled = !isVisible;
        });
    };

    if (roleSelect instanceof HTMLSelectElement) {
        roleSelect.addEventListener('change', updateRoleSections);
        updateRoleSections();
    }

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.confirm ?? 'Lanjutkan tindakan ini?')) {
                event.preventDefault();
            }
        });
    });
});
