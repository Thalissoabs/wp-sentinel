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

/* Guardião — conforto de interface, não requisito.
 *
 * Clicar num nível preenche os números; editar um número marca "Personalizado";
 * o resumo acompanha em tempo real. Sem JavaScript o servidor aplica o nível
 * escolhido no rádio, então a tela continua funcionando.
 */
(function () {
	'use strict';

	function initGuard() {
		var card = document.getElementById('sentinel-guard');
		if (!card) {
			return;
		}

		var form = card.querySelector('.sentinel__guardform');
		if (!form) {
			return;
		}

		var presets = {};
		try {
			presets = JSON.parse(form.getAttribute('data-presets') || '{}');
		} catch (e) {
			presets = {};
		}

		var inputs = {};
		Array.prototype.forEach.call(form.querySelectorAll('input[data-k]'), function (input) {
			inputs[input.getAttribute('data-k')] = input;
		});

		var tiles = Array.prototype.slice.call(form.querySelectorAll('.sentinel__tile'));
		var summary = document.getElementById('sentinel-guard-summary');

		function markTile(name) {
			tiles.forEach(function (tile) {
				tile.classList.toggle('is-selected', tile.getAttribute('data-preset') === name);
			});
			var radio = form.querySelector('input[name="sentinel[guard_preset]"][value="' + name + '"]');
			if (radio) {
				radio.checked = true;
			}
		}

		function detectPreset() {
			var names = Object.keys(presets);
			for (var i = 0; i < names.length; i++) {
				var preset = presets[names[i]];
				var ok = true;
				for (var key in preset) {
					if (!Object.prototype.hasOwnProperty.call(preset, key)) {
						continue;
					}
					if (key === 'label' || key === 'desc' || !inputs[key]) {
						continue;
					}
					if (String(inputs[key].value) !== String(preset[key])) {
						ok = false;
						break;
					}
				}
				if (ok) {
					return names[i];
				}
			}
			return 'custom';
		}

		function updateSummary() {
			if (!summary || !inputs.general || !inputs.search) {
				return;
			}
			summary.innerHTML = 'Hoje: cada visitante pode abrir <b>' + (inputs.general.value || '—') +
				' páginas</b> e fazer <b>' + (inputs.search.value || '—') +
				' buscas</b> por minuto. Passando disso, recebe “espere” por até 1 minuto.';

			// O aviso do campo vive dentro do acordeão; repetir no resumo garante
			// que ele apareça mesmo com os ajustes avançados fechados.
			if (inputs.search.value !== '' && Number(inputs.search.value) < 5) {
				var warn = document.createElement('span');
				warn.className = 'sentinel__warn';
				warn.textContent = 'Atenção: menos de 5 buscas por minuto pode barrar visitantes.';
				summary.appendChild(warn);
			}
		}

		function warnSearch() {
			if (!inputs.search) {
				return;
			}
			var wrap = inputs.search.parentNode;
			var old = wrap.querySelector('.sentinel__warn');
			if (old) {
				old.parentNode.removeChild(old);
			}
			if (inputs.search.value !== '' && Number(inputs.search.value) < 5) {
				var span = document.createElement('span');
				span.className = 'sentinel__warn';
				span.textContent = 'abaixo de 5 pode incomodar visitantes';
				wrap.appendChild(span);
			}
		}

		function applyPreset(name) {
			var preset = presets[name];
			if (!preset) {
				return;
			}
			for (var key in preset) {
				if (!Object.prototype.hasOwnProperty.call(preset, key)) {
					continue;
				}
				if (key === 'label' || key === 'desc') {
					continue;
				}
				if (inputs[key]) {
					inputs[key].value = preset[key];
				}
			}
			markTile(name);
			updateSummary();
			warnSearch();
		}

		tiles.forEach(function (tile) {
			if (!tile.querySelector('input[type="radio"]')) {
				return;
			}
			tile.addEventListener('click', function () {
				var name = tile.getAttribute('data-preset');
				if (name === 'custom') {
					markTile('custom');
					return;
				}
				applyPreset(name);
			});
		});

		// "usar 20": o valor sai do próprio selo "Recomendado" da linha, para
		// não existir uma segunda tabela de números dentro do JavaScript.
		Array.prototype.forEach.call(form.querySelectorAll('.sentinel__userec'), function (button) {
			button.addEventListener('click', function () {
				var key = button.getAttribute('data-rec');
				var row = button.closest('tr');
				var chip = row ? row.querySelector('.sentinel__rec') : null;
				var value = chip ? parseInt(chip.textContent, 10) : NaN;
				if (!inputs[key] || isNaN(value)) {
					return;
				}
				inputs[key].value = value;
				markTile(detectPreset());
				updateSummary();
				warnSearch();
			});
		});

		Array.prototype.forEach.call(form.querySelectorAll('input[data-k]'), function (input) {
			input.addEventListener('input', function () {
				markTile(detectPreset());
				updateSummary();
				warnSearch();
			});
		});

		markTile(detectPreset());
		warnSearch();
	}

	document.addEventListener('DOMContentLoaded', initGuard);
}());
