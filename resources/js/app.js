import './bootstrap';
import LogRocket from 'logrocket';

try {
    const isLocalHost = ['localhost', '127.0.0.1', '::1'].includes(window.location.hostname);
    if (isLocalHost) {
        LogRocket.init('efiuqh/demo1');
        window.LogRocket = LogRocket;
    }
} catch (e) {
    console.warn('No se pudo inicializar LogRocket:', e);
}
