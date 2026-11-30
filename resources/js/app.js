
// ---- PWA: service worker y botón "Instalar app" ----
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
    });
}

let installPrompt = null;
const toggleInstallButtons = (show) => document.querySelectorAll('[data-install-app]').forEach((b) => b.toggleAttribute('hidden', !show));

window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    installPrompt = event;
    toggleInstallButtons(true);
});

window.addEventListener('appinstalled', () => {
    installPrompt = null;
    toggleInstallButtons(false);
});

document.addEventListener('click', (event) => {
    if (event.target.closest('[data-install-app]') && installPrompt) {
        installPrompt.prompt();
        installPrompt.userChoice.finally(() => {
            installPrompt = null;
            toggleInstallButtons(false);
        });
    }
});

document.addEventListener('livewire:navigated', () => toggleInstallButtons(installPrompt !== null));
