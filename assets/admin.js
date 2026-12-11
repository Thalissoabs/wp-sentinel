/* Sentinel — admin (interações mínimas, sem dependências).
 *
 * O token do endpoint REST aparece mascarado; este script só alterna entre
 * "mostrar" e "ocultar". Nota: o valor completo vem do atributo data-full,
 * ou seja, o token continua acessível a quem já está logado como admin —
 * a máscara existe para screenshot/tela compartilhada, não como controle.
 */
(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		var button = document.getElementById('sentinel-toggle-token');
		var token = document.querySelector('.sentinel__token');
		if (!button || !token) {
			return;
		}

		var full = token.getAttribute('data-full') || '';

		button.addEventListener('click', function () {
			var hidden = token.textContent.indexOf('…') !== -1;
			token.textContent = hidden ? full : full.slice(0, 8) + '…';
			button.textContent = hidden ? 'ocultar' : 'mostrar';
		});
	});
}());
