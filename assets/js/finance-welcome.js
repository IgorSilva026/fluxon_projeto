const welcomeNotice = document.getElementById('aviso-boas-vindas');
document.getElementById('fechar-boas-vindas').addEventListener('submit', (event) => {
    event.preventDefault();
    welcomeNotice.remove();
    document.getElementById('finance-main').focus();
});
window.addEventListener('pageshow', (event) => {
    if (event.persisted) welcomeNotice.remove();
});
