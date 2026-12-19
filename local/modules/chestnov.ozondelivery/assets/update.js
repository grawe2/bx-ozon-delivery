// The server includes this script only after a confirmed, successful preparation step.
(() => {
    const form = document.getElementById('ch-oz-apply');
    if (!form?.querySelector('input[type="hidden"][name="confirm"][value="Y"]')) return;
    let sent = false;
    form.addEventListener('submit', event => {
        if (sent) event.preventDefault();
        sent = true;
    });
    setTimeout(() => { if (!sent && form.isConnected) form.requestSubmit(); }, 500);
})();
