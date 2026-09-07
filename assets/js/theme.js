function setTheme(theme) {
    if (theme === 'system') {
        document.documentElement.removeAttribute('data-theme');
    } else {
        document.documentElement.setAttribute('data-theme', theme);
    }
    
    // Fallback to '/' if BASE_URL is not set globally
    let base = '/';
    if (typeof window.BASE_URL === 'string' && window.BASE_URL !== '') {
        base = window.BASE_URL + '/';
    } else {
        const path = window.location.pathname;
        if (path.indexOf('/pn-mcq/') !== -1) {
            base = path.substring(0, path.indexOf('/pn-mcq/') + 8);
        }
    }
    
    document.cookie = "pnq_theme=" + encodeURIComponent(theme) + "; path=" + base + "; max-age=31536000; SameSite=Lax";
}
