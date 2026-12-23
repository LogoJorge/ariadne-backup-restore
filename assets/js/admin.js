(function ($) {
	'use strict';

	var currentOperation = '';

	function failure(xhr, textStatus, errorThrown) {
		var status = xhr && xhr.status ? xhr.status : '?';
		var detail = '';

		if (xhr && xhr.responseText) {
			try {
				var parsed = JSON.parse(xhr.responseText);
				detail = (parsed.data && parsed.data.message) || parsed.message || '';
			} catch (e) {
				detail = $.trim(String(xhr.responseText).replace(/<[^>]*>/g, ' ')).substring(0, 400);
			}
		}
		if (!detail && errorThrown) {
			detail = String(errorThrown);
		}
		return ARIADNE.i18n.http_error + ' (HTTP ' + status + ', ' + textStatus + ')' + (detail ? ': ' + detail : '');
	}

	function reportFailure($target, xhr, textStatus, errorThrown) {
		var message = ARIADNE.i18n.error + ' ' + failure(xhr, textStatus, errorThrown);
		if ($target && $target.length) {
			writeLog($target, message);
		} else {
			window.alert(message);
		}
	}

	function post(action, data) {
		return $.ajax({
			url: ARIADNE.ajaxurl,
			type: 'POST',
			dataType: 'json',
			data: $.extend({ action: action, nonce: ARIADNE.nonce }, data || {})
		});
	}

	/* El log tiene altura fija (.ariadne-log, 260 px). Sin esto, cada fase
	 * nueva se escribe debajo del borde visible y parece que el proceso se
	 * quedó colgado, aunque el servidor siga avanzando. */
	function scrollLogToBottom($log) {
		if (!$log || !$log.length) {
			return;
		}
		var node = $log.get(0);
		if (node && typeof node.scrollHeight === 'number') {
			node.scrollTop = node.scrollHeight;
		}
	}

	function appendLog($log, text) {
		if (!$log || !$log.length || !text) {
			return;
		}
		$log.append(text);
		scrollLogToBottom($log);
	}

	function writeLog($log, text) {
		if (!$log || !$log.length) {
			return;
		}
		$log.text(text);
		scrollLogToBottom($log);
	}

	/* El id de operación lo genera el servidor; el navegador nunca lo inventa. */
	function resetAnalysis() {
		$('#ariadne-source-url').text(ARIADNE.i18n.source_unknown);
		$('#ariadne-package-date').text(ARIADNE.i18n.package_date + ' ' + ARIADNE.i18n.package_date_unknown);
		$('#ariadne-url-pairs').val('');
		$('#ariadne-preflight-ok').val('');
		$('#ariadne-prefix-warning').text('').prop('hidden', true);
		$('#ariadne-preflight-warnings').text('').prop('hidden', true);
		$('#ariadne-btn-cleanup').prop('disabled', false);
	}

	function setProgress($bar, percent, message) {
		var value = Math.max(0, Math.min(100, Math.round(percent)));
		$bar.find('div').css('width', value + '%');
		$('#' + $bar.attr('id') + '-text').text(value + '%' + (message ? ' — ' + message : ''));
	}

	function phasePercent(phase, phases) {
		var index = $.inArray(phase, phases);
		if (index < 0) {
			return 0;
		}
		return Math.round((index / phases.length) * 100);
	}

	/* Panel de configuración de PHP: alertas, copiar y aplicar. */
	function refreshIni() {
		var profile = $('#ariadne-ini-profile').val() || 'sitio_pequeno';
		$('#ariadne-ini-preview').val(ARIADNE.ini_profiles[profile] || '');
		$('#ariadne-link-ini').attr('href', ARIADNE.admin_post
			+ '?action=ariadne_download_user_ini'
			+ '&profile=' + encodeURIComponent(profile)
			+ '&nonce=' + encodeURIComponent(ARIADNE.config_nonce));
	}

	function configMessage(message, isError) {
		$('#ariadne-config-message')
			.toggleClass('ariadne-config-error', !!isError)
			.text(message || '');
	}

	refreshIni();

	$('#ariadne-ini-profile').on('change', refreshIni);

	$('#ariadne-btn-copy-ini').on('click', function () {
		var text = $('#ariadne-ini-preview').val();
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(function () {
				configMessage(ARIADNE.i18n.copied, false);
			}, function () {
				configMessage(ARIADNE.i18n.error + ' clipboard', true);
			});
			return;
		}
		$('#ariadne-ini-preview').select();
		try {
			document.execCommand('copy');
			configMessage(ARIADNE.i18n.copied, false);
		} catch (e) {
			configMessage(ARIADNE.i18n.error + ' clipboard', true);
		}
	});

	$('#ariadne-btn-apply-ini').on('click', function () {
		if (!window.confirm(ARIADNE.i18n.apply_confirm)) {
			return;
		}
		configMessage('', false);
		post('ariadne_apply_ini', {
			profile: $('#ariadne-ini-profile').val(),
			confirm: 'APLICAR'
		}).done(function (response) {
			configMessage(response.success ? response.data.message : ARIADNE.i18n.error + ' ' + response.data.message, !response.success);
		}).fail(function (xhr, textStatus, errorThrown) {
			configMessage(failure(xhr, textStatus, errorThrown), true);
		});
	});

	/* Enlaces de descarga con nonce, sin formularios ni scripts públicos. */
	function downloadUrl(action, params) {
		var url = ARIADNE.admin_post + '?action=' + encodeURIComponent(action);
		$.each(params || {}, function (key, value) {
			url += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(value);
		});
		return url;
	}

	function updateLogLink() {
		var $link = $('#ariadne-link-log');
		var operation = currentOperation || $('#ariadne-operation').val();
		if (!$link.length) {
			return;
		}
		if (!operation) {
			$link.attr('href', '#').addClass('disabled');
			return;
		}
		$link.attr('href', downloadUrl('ariadne_download_log', {
			id: operation,
			nonce: ARIADNE.download_nonce
		})).removeClass('disabled');
	}

	updateLogLink();

	/* Limpieza de restos de exportaciones, con confirmación explícita. */
	$('#ariadne-btn-cleanup-exports').on('click', function () {
		var confirmation = window.prompt(ARIADNE.i18n.cleanup_exports_confirm);
		if ('LIMPIAR' !== confirmation) {
			return;
		}
		var $message = $('#ariadne-cleanup-exports-message');
		$message.removeClass('ariadne-config-error').text('');
		post('ariadne_cleanup_exports', { confirm: confirmation })
			.done(function (response) {
				if (!response.success) {
					$message.addClass('ariadne-config-error').text(ARIADNE.i18n.error + ' ' + response.data.message);
					return;
				}
				$message.text(response.data.message);
				window.setTimeout(function () { window.location.reload(); }, 1200);
			})
			.fail(function (xhr, textStatus, errorThrown) {
				reportFailure($message, xhr, textStatus, errorThrown);
			});
	});

	/* Exportación por fases con porcentaje real. */
	$('#ariadne-export-form').on('submit', function (e) {
		e.preventDefault();

		var $form = $(this);
		var $log = $('#ariadne-log');
		var $bar = $('#ariadne-export-progress');
		var data = {};

		$.each($form.serializeArray(), function (_, field) {
			data[field.name] = field.value;
		});
		data.plugins = $form.find('input[name="plugins[]"]:checked').map(function () {
			return $(this).val();
		}).get();
		data.excluded_tables = (data.excluded_tables || '').split(/\r?\n/).map(function (s) {
			return $.trim(s);
		}).filter(Boolean);

		$('#ariadne-export-result').prop('hidden', true).empty();
		setProgress($bar, 0, ARIADNE.i18n.preparing);
		writeLog($log, ARIADNE.i18n.preparing);
		$('#ariadne-btn-export').prop('disabled', true);

		function finish(d) {
			var url = d.download_url || (ARIADNE.admin_post + '?action=ariadne_download_package'
				+ '&id=' + encodeURIComponent(d.operation_id)
				+ '&filename=' + encodeURIComponent(d.filename || 'paquete.wpbk')
				+ '&nonce=' + encodeURIComponent(ARIADNE.download_nonce));

			var $result = $('#ariadne-export-result');
			$result.prop('hidden', false).empty();
			$result.append('<h2>' + ARIADNE.i18n.done + '</h2>');
			var $download = $('<a class="button button-primary"></a>')
				.attr('href', url)
				.text('Descargar ' + (d.filename || 'paquete.wpbk'));
			$result.append($('<p></p>').append($download));
			$result.append($('<p class="description"></p>').text(ARIADNE.i18n.download_note));
			$result.append('<p><a class="button" href="' + downloadUrl('ariadne_download_log', {
				id: d.operation_id,
				nonce: ARIADNE.download_nonce
			}) + '">' + ARIADNE.i18n.download_log + '</a></p>');
			currentOperation = d.operation_id;
			updateLogLink();

			var stats = d.stats || {};
			var $details = $('<ul></ul>');
			$details.append($('<li></li>').text(ARIADNE.i18n.package_saved + ' ' + (d.filename || 'paquete.wpbk')));
			$details.append($('<li></li>').text('Fecha y hora: ' + (d.created_at_display || ARIADNE.i18n.package_date_unknown)));
			$details.append($('<li></li>').text('Tablas: ' + (stats.tables || 0)));
			$details.append($('<li></li>').text('Filas: ' + (stats.rows || 0)));
			$details.append($('<li></li>').text('SQL gzip: ' + (stats.bytes || 0) + ' bytes'));
			if (stats.views_skipped) {
				$details.append($('<li></li>').text('Vistas SQL omitidas: ' + stats.views_skipped));
			}
			if (d.excluded_archives && d.excluded_archives.count) {
				$details.append($('<li></li>').text(
					ARIADNE.i18n.excluded_archives + ' ' + d.excluded_archives.count
					+ ' (' + d.excluded_archives.bytes + ' bytes)'
				));
			}
			var $sha = $('<li></li>').text('SHA-256: ');
			$sha.append($('<code></code>').text(d.sha256 || ''));
			$details.append($sha);
			$result.append($details);
			var $pre = $('<pre></pre>').text(JSON.stringify(d.manifest || {}, null, 2));
			$result.append($pre);
			writeLog($log, ARIADNE.i18n.done);
			$('#ariadne-btn-export').prop('disabled', false);
		}

		function step(operation) {
			post('ariadne_export_step', { operation: operation })
				.done(function (response) {
					if (!response.success) {
						setProgress($bar, 0, response.data.message);
						writeLog($log, ARIADNE.i18n.error + ' ' + response.data.message);
						$('#ariadne-btn-export').prop('disabled', false);
						return;
					}
					var d = response.data;
					var progress = d.progress || {};
					setProgress($bar, progress.percent || 0, progress.message || d.phase);
					writeLog($log, (progress.message || d.phase) + '\n');
					if (d.done || !d.next) {
						finish(d);
						return;
					}
					step(operation);
				})
				.fail(function (xhr, textStatus, errorThrown) {
					reportFailure($log, xhr, textStatus, errorThrown);
					$('#ariadne-btn-export').prop('disabled', false);
				});
		}

		post('ariadne_export_start', data)
			.done(function (response) {
				if (!response.success) {
					writeLog($log, ARIADNE.i18n.error + ' ' + response.data.message);
					$('#ariadne-btn-export').prop('disabled', false);
					return;
				}
				step(response.data.operation_id);
			})
			.fail(function (xhr, textStatus, errorThrown) {
				reportFailure($log, xhr, textStatus, errorThrown);
				$('#ariadne-btn-export').prop('disabled', false);
			});
	});

	/* Subida de un solo archivo con progreso del navegador y un reintento. */
	$('#ariadne-file').on('change', function () {
		var file = this.files[0];
		if (!file) {
			return;
		}

		var $bar = $('#ariadne-upload-progress');
		if (ARIADNE.max_upload > 0 && file.size > ARIADNE.max_upload) {
			setProgress($bar, 0, ARIADNE.i18n.too_big);
			return;
		}
		if (ARIADNE.account_free > 0 && file.size > ARIADNE.account_free) {
			setProgress($bar, 0, ARIADNE.i18n.account_space_short);
			return;
		}

		resetAnalysis();
		$('#ariadne-operation').val('');
		$('#ariadne-operation-token').val('');
		currentOperation = '';
		updateLogLink();
		setProgress($bar, 0, ARIADNE.i18n.uploading);

		function send(attempt) {
			var body = new FormData();
			body.append('action', 'ariadne_upload_single');
			body.append('nonce', ARIADNE.nonce);
			body.append('package', file, file.name);

			$.ajax({
				url: ARIADNE.ajaxurl,
				type: 'POST',
				data: body,
				processData: false,
				contentType: false,
				dataType: 'json',
				xhr: function () {
					var xhr = $.ajaxSettings.xhr();
					if (xhr.upload) {
						xhr.upload.addEventListener('progress', function (event) {
							if (event.lengthComputable) {
								setProgress($bar, (event.loaded / event.total) * 100, ARIADNE.i18n.uploading);
							}
						}, false);
					}
					return xhr;
				}
			}).done(function (response) {
				if (!response.success) {
					setProgress($bar, 0, response.data.message);
					return;
				}
				currentOperation = response.data.operation;
				$('#ariadne-operation').val(response.data.operation);
				if (response.data.token) {
					$('#ariadne-operation-token').val(response.data.token);
				}
				setProgress($bar, 100, response.data.message);
				writeLog($('#ariadne-restore-log'), ARIADNE.i18n.length_label + ' ' + response.data.size + ' bytes\n'
					+ ARIADNE.i18n.fingerprint_label + ' ' + (response.data.fingerprint || '')
					+ '\n' + response.data.file);
				updateLogLink();
			}).fail(function (xhr, textStatus, errorThrown) {
				var retryable = !xhr || !xhr.status || xhr.status >= 500;
				if (retryable && attempt < 2) {
					setProgress($bar, 0, ARIADNE.i18n.retrying);
					send(attempt + 1);
					return;
				}
				reportFailure($('#ariadne-restore-log'), xhr, textStatus, errorThrown);
			});
		}

		send(1);
	});

	/* Paquetes ya presentes en el servidor: se reutilizan sin volver a subirlos. */
	function packageOrigin(origin) {
		var labels = {
			uploads: ARIADNE.i18n.from_uploads,
			backups: ARIADNE.i18n.from_backups,
			packages: ARIADNE.i18n.from_packages
		};
		return labels[origin] || origin;
	}

	function loadExistingPackages() {
		var $target = $('#ariadne-existing-packages');
		if (!$target.length) {
			return;
		}
		$target.text(ARIADNE.i18n.detecting);
		post('ariadne_list_packages', {}).done(function (response) {
			if (!response.success) {
				$target.text(ARIADNE.i18n.error + ' ' + response.data.message);
				return;
			}
			var items = response.data.items || [];
			if (!items.length) {
				$target.text(ARIADNE.i18n.no_packages);
				return;
			}
			$target.empty();
			$.each(items, function (index, item) {
				var state = item.checksum_state || (item.checksum_ok ? 'ok' : 'unchecked');
				var ok = state === 'ok';
				var unchecked = state === 'unchecked';
				var label = unchecked ? ARIADNE.i18n.checksum_unchecked
					: (ok ? ARIADNE.i18n.checksum_ok : ARIADNE.i18n.checksum_bad);
				var icon = unchecked ? 'dashicons-minus' : (ok ? 'dashicons-yes-alt' : 'dashicons-warning');
				var cssClass = unchecked ? 'ariadne-check-neutral' : (ok ? 'ariadne-check-ok' : 'ariadne-check-bad');
				var $row = $('<div class="ariadne-package-row"></div>');
				var $info = $('<div class="ariadne-package-info"></div>');
				$info.append($('<strong></strong>').text(item.name));
				$info.append(document.createTextNode(' '));
				$info.append($('<span></span>')
					.addClass('dashicons ariadne-check ' + icon)
					.attr('title', (item.checksum_detail || label) + ' — ' + label)
					.attr('aria-label', label));
				$info.append($('<span class="ariadne-check-label"></span>')
					.addClass(cssClass)
					.text(label));
				$info.append(document.createTextNode(' '));
				$info.append($('<span class="ariadne-package-meta"></span>').text(
					item.size_display + ' · ' + item.date_display + ' · ' + packageOrigin(item.origin)
				));
				$info.append($('<br>'));
				$info.append($('<code class="ariadne-package-hash"></code>').text(
					item.sha256 || ARIADNE.i18n.sha_not_calculated
				));
				if (!ok && item.checksum_detail) {
					$info.append($('<br>'));
					$info.append($('<span class="ariadne-check-detail"></span>').text(item.checksum_detail));
				}
				var $actions = $('<div class="ariadne-package-actions"></div>');
				$actions.append($('<button type="button" class="button ariadne-use-package"></button>')
					.text(ARIADNE.i18n.use_package)
					.attr('data-path', item.path)
					.attr('data-ok', ok ? '1' : '0'));
				$actions.append($('<button type="button" class="button-link-delete ariadne-delete-package"></button>')
					.text(ARIADNE.i18n.delete_package)
					.attr('data-path', item.path)
					.attr('data-name', item.name));
				$row.append($info).append($actions);
				$target.append($row);
			});
		}).fail(function (xhr, textStatus, errorThrown) {
			reportFailure($target, xhr, textStatus, errorThrown);
		});
	}

	loadExistingPackages();

	$(document).on('click', '.ariadne-use-package', function () {
		var $button = $(this);
		var $log = $('#ariadne-restore-log');
		if ('0' === $button.attr('data-ok') && !window.confirm(ARIADNE.i18n.use_bad_confirm)) {
			return;
		}
		// El paquete nuevo sustituye al analizado antes: no se pueden mostrar
		// su URL, fecha ni pares con el id de la operación nueva.
		resetAnalysis();
		$button.prop('disabled', true);
		setProgress($('#ariadne-upload-progress'), 100, ARIADNE.i18n.detecting);
		post('ariadne_use_package', { path: $button.attr('data-path') })
			.done(function (response) {
				if (!response.success) {
					setProgress($('#ariadne-upload-progress'), 0, ARIADNE.i18n.error + ' ' + response.data.message);
					writeLog($log, ARIADNE.i18n.error + ' ' + response.data.message);
					$button.prop('disabled', false);
					return;
				}
				$('#ariadne-operation').val(response.data.operation);
				$('#ariadne-operation-token').val(response.data.token);
				currentOperation = response.data.operation;
				$('#ariadne-file').val('');
				$('.ariadne-use-package').removeClass('button-primary').prop('disabled', false);
				$button.addClass('button-primary');
				setProgress($('#ariadne-upload-progress'), 100, response.data.message);
				writeLog($log, ARIADNE.i18n.length_label + ' ' + response.data.size + ' bytes\n'
					+ ARIADNE.i18n.fingerprint_label + ' ' + (response.data.fingerprint || '')
					+ '\n' + response.data.file + '\n' + ARIADNE.i18n.analyze_hint);
				updateLogLink();
			})
			.fail(function (xhr, textStatus, errorThrown) {
				$button.prop('disabled', false);
				reportFailure($log, xhr, textStatus, errorThrown);
			});
	});

	$(document).on('click', '.ariadne-delete-package', function () {
		var $button = $(this);
		var name = $button.attr('data-name') || '';
		if (!window.confirm(ARIADNE.i18n.delete_confirm.replace('%s', name))) {
			return;
		}
		var $message = $('#ariadne-packages-message');
		$button.prop('disabled', true);
		post('ariadne_delete_package', { path: $button.attr('data-path') })
			.done(function (response) {
				if (!response.success) {
					$message.text(ARIADNE.i18n.error + ' ' + response.data.message);
					$button.prop('disabled', false);
					return;
				}
				$message.text(response.data.message);
				loadExistingPackages();
			})
			.fail(function (xhr, textStatus, errorThrown) {
				$button.prop('disabled', false);
				reportFailure($message, xhr, textStatus, errorThrown);
			});
	});

	$('#ariadne-btn-preflight').on('click', function () {
		var $log = $('#ariadne-restore-log');
		var $warnings = $('#ariadne-preflight-warnings');
		$warnings.text('').prop('hidden', true);
		setProgress($('#ariadne-restore-status'), 5, ARIADNE.i18n.verifying);
		post('ariadne_preflight', {
			operation: $('#ariadne-operation').val(),
			prefix_target: $('#ariadne-prefix-target').val(),
			sync_config: $('#ariadne-sync-config').is(':checked') ? 1 : 0,
			verify_integrity: $('#ariadne-verify-integrity').is(':checked') ? 1 : 0
		}).done(function (response) {
			writeLog($log, response.success ? response.data.message : ARIADNE.i18n.error + ' ' + response.data.message);
			if (response.success) {
				if (response.data.warnings && response.data.warnings.length) {
					$warnings.text(response.data.warnings.join('\n')).prop('hidden', false);
					appendLog($log, '\n' + response.data.warnings.join('\n'));
				}
				var $warning = $('#ariadne-prefix-warning');
				if (response.data.config_mismatch) {
					var template = $('#ariadne-sync-config').is(':checked')
						? ARIADNE.i18n.prefix_mismatch_sync
						: ARIADNE.i18n.prefix_mismatch_nosync;
					$warning.text(template.replace('%1$s', $('#ariadne-prefix-target').val()).replace('%2$s', response.data.config_prefix)).prop('hidden', false);
				} else {
					$warning.text('').prop('hidden', true);
				}
				$('#ariadne-preflight-ok').val('1');
				if (response.data.source_site_url) {
					var sourceText = ARIADNE.i18n.source_declared + ' ' + response.data.source_site_url;
					if (response.data.source_admin_url && response.data.source_admin_url !== response.data.source_site_url) {
						sourceText += ' · siteurl: ' + response.data.source_admin_url;
					}
					$('#ariadne-source-url').text(sourceText);
				}
				if (response.data.destination_url) {
					$('#ariadne-destination-url').text(response.data.destination_url
						+ (response.data.destination_admin_url && response.data.destination_admin_url !== response.data.destination_url
							? ' · siteurl: ' + response.data.destination_admin_url : ''));
				}
				if (response.data.created_at_display) {
					$('#ariadne-package-date').text(ARIADNE.i18n.package_date + ' '
						+ response.data.created_at_display
						+ (response.data.package_filename ? ' (' + response.data.package_filename + ')' : ''));
				}
				if (response.data.url_pairs && !$.trim($('#ariadne-url-pairs').val())) {
					$('#ariadne-url-pairs').val($.map(response.data.url_pairs, function (pair) {
						return pair.from + '|' + pair.to;
					}).join('\n'));
				}
				currentOperation = $('#ariadne-operation').val();
				updateLogLink();
			}
		}).fail(function (xhr, textStatus, errorThrown) {
			reportFailure($log, xhr, textStatus, errorThrown);
		});
	});

	function restoreOptions() {
		return {
			operation: $('#ariadne-operation').val(),
			operation_token: $('#ariadne-operation-token').val(),
			user_strategy: $('#ariadne-user-strategy').val(),
			default_author: $('#ariadne-default-author').val(),
			prefix_target: $('#ariadne-prefix-target').val(),
			sync_config: $('#ariadne-sync-config').is(':checked') ? 1 : 0,
			preserve: $('#ariadne-preserve').is(':checked') ? 1 : 0,
			rewrite: $('#ariadne-rewrite').is(':checked') ? 1 : 0,
			dry_run: $('#ariadne-dry-run').is(':checked') ? 1 : 0,
			url_pairs: $('#ariadne-url-pairs').val()
		};
	}

	function runPhases(startPhase) {
		var $log = $('#ariadne-restore-log');
		var $bar = $('#ariadne-restore-status');
		var phase = startPhase;

		if (!$('#ariadne-operation').val()) {
			writeLog($log, ARIADNE.i18n.error + ' ' + ARIADNE.i18n.upload_first);
			return;
		}

		function next() {
			if (!phase) {
				setProgress($bar, 100, ARIADNE.i18n.done);
				appendLog($log, '\n' + ARIADNE.i18n.done + '\n');
				return;
			}
			setProgress($bar, phasePercent(phase, ARIADNE.phases), phase);
			post('ariadne_step', $.extend(restoreOptions(), { phase: phase }))
				.done(function (response) {
					if (!response.success) {
						appendLog($log, '\n' + ARIADNE.i18n.error + ' ' + response.data.message + '\n');
						return;
					}
					if (response.data.mensaje) {
						appendLog($log, phase + ': ' + response.data.mensaje + '\n');
					}
					if (response.data.report) {
						appendLog($log, JSON.stringify(response.data.report, null, 2) + '\n');
					}
					updateLogLink();
					phase = response.data.next;
					next();
				})
				.fail(function (xhr, textStatus, errorThrown) {
					reportFailure($log, xhr, textStatus, errorThrown);
				});
		}
		next();
	}

	$('#ariadne-btn-start').on('click', function () {
		if ('1' !== $('#ariadne-preflight-ok').val()) {
			writeLog($('#ariadne-restore-log'), ARIADNE.i18n.error + ' ' + ARIADNE.i18n.analyze_first);
			return;
		}
		runPhases('preflight');
	});

	$('#ariadne-btn-resume').on('click', function () {
		var $log = $('#ariadne-restore-log');
		if (!$('#ariadne-operation').val()) {
			writeLog($log, ARIADNE.i18n.error + ' ' + ARIADNE.i18n.upload_first);
			return;
		}
		post('ariadne_resume', {
			operation: $('#ariadne-operation').val(),
			operation_token: $('#ariadne-operation-token').val()
		}).done(function (response) {
			if (!response.success) {
				writeLog($log, ARIADNE.i18n.error + ' ' + response.data.message);
				return;
			}
			appendLog($log, '\n' + response.data.message + '\n');
			runPhases(response.data.phase);
		}).fail(function (xhr, textStatus, errorThrown) {
			reportFailure($log, xhr, textStatus, errorThrown);
		});
	});

	$('#ariadne-btn-rollback').on('click', function () {
		if (!window.confirm('Revertir a las tablas *_old_*?')) {
			return;
		}
		var $log = $('#ariadne-restore-log');
		post('ariadne_rollback', { operation: $('#ariadne-operation').val() })
			.done(function (response) {
				appendLog($log, '\n' + (response.success ? response.data.mensaje : ARIADNE.i18n.error + ' ' + response.data.message) + '\n');
				if (response.success) {
					// Las tablas *_old_* son ahora la única copia.
					$('#ariadne-btn-cleanup').prop('disabled', true);
					$('#ariadne-preflight-ok').val('');
				}
			})
			.fail(function (xhr, textStatus, errorThrown) {
				reportFailure($log, xhr, textStatus, errorThrown);
			});
	});

	$('#ariadne-btn-cleanup').on('click', function () {
		var confirmation = window.prompt('Escribe LIMPIAR para borrar las tablas *_old_* y los archivos temporales.');
		if ('LIMPIAR' !== confirmation) {
			return;
		}
		var $log = $('#ariadne-restore-log');
		post('ariadne_cleanup', {
			operation: $('#ariadne-operation').val(),
			confirm: confirmation
		}).done(function (response) {
			appendLog($log, '\n' + (response.success ? response.data.mensaje : ARIADNE.i18n.error + ' ' + response.data.message) + '\n');
		}).fail(function (xhr, textStatus, errorThrown) {
			reportFailure($log, xhr, textStatus, errorThrown);
		});
	});

	$('#ariadne-btn-prefix-preview').on('click', function () {
		var $result = $('#ariadne-prefix-result');
		post('ariadne_prefix_preview', {
			old_prefix: $('#ariadne-old-prefix').val(),
			new_prefix: $('#ariadne-new-prefix').val()
		}).done(function (response) {
			$result.text(response.success ? JSON.stringify(response.data, null, 2) : ARIADNE.i18n.error + ' ' + response.data.message);
		}).fail(function (xhr, textStatus, errorThrown) {
			reportFailure($result, xhr, textStatus, errorThrown);
		});
	});

	$('#ariadne-btn-prefix-run').on('click', function () {
		window.alert('La ejecución de refactorización se habilitará en la siguiente iteración. Por ahora usa la vista previa.');
	});
})(jQuery);
