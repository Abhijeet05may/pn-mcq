function setTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    const path = window.location.pathname;
    let base = '/';
    if (path.indexOf('/mcq/') !== -1) {
        base = path.substring(0, path.indexOf('/mcq/') + 5);
    }
    document.cookie = "pnq_theme=" + theme + "; path=" + base + "; max-age=31536000; SameSite=Lax";
}
