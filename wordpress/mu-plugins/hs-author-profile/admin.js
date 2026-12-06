(function () {
	'use strict';

	var root = document.querySelector('.hs-author-profile-admin');
	if (!root) {
		return;
	}

	var defaultName = root.getAttribute('data-wp-display-name') || '';
	var defaultCta = 'Подписаться';

	var nameInput = document.getElementById('hs-author-custom-name');
	var titleInput = document.getElementById('hs-author-title');
	var bioInput = document.getElementById('hs-author-bio');
	var bioCounter = document.getElementById('hs-author-bio-counter');
	var socialUrlInput = document.getElementById('hs-author-social-url');
	var socialLabelInput = document.getElementById('hs-author-social-label');
	var enabledInput = document.getElementById('hs-author-card-enabled');
	var avatarIdInput = document.getElementById('hs-author-avatar-id');
	var avatarThumb = document.getElementById('hs-author-avatar-thumb');
	var avatarFallback = document.getElementById('hs-author-avatar-fallback');
	var avatarPickBtn = document.getElementById('hs-author-avatar-pick');
	var avatarRemoveBtn = document.getElementById('hs-author-avatar-remove');
	var dirtyStatus = root.querySelector('[data-hs-dirty-status]');

	var preview = root.querySelector('[data-hs-author-preview="1"]');
	var previewName = preview ? preview.querySelector('[data-hs-preview-field="name"]') : null;
	var previewTitle = preview ? preview.querySelector('[data-hs-preview-field="title"]') : null;
	var previewBio = preview ? preview.querySelector('[data-hs-preview-field="bio"]') : null;
	var previewActions = preview ? preview.querySelector('[data-hs-preview-field="actions"]') : null;
	var previewCta = preview ? preview.querySelector('[data-hs-preview-field="cta"]') : null;
	var previewSocials = preview ? preview.querySelector('[data-hs-preview-field="socials"]') : null;
	var previewAvatarImg = preview ? preview.querySelector('[data-hs-preview-field="avatar-img"]') : null;
	var previewAvatarInitials = preview ? preview.querySelector('[data-hs-preview-field="avatar-initials"]') : null;
	var previewStatus = root.querySelector('[data-hs-preview-status]');
	var extraInputs = Array.prototype.slice.call(root.querySelectorAll('[data-hs-extra-social]'));
	var titleChips = Array.prototype.slice.call(root.querySelectorAll('[data-hs-title-chip]'));

	var initialAvatarUrl = avatarThumb ? avatarThumb.getAttribute('src') || '' : '';

	function computeInitials(name) {
		var clean = (name || '').trim();
		if (!clean) {
			return 'A';
		}
		var parts = clean.split(/\s+/);
		var first = parts[0] ? parts[0].charAt(0) : 'A';
		var second = parts[1] ? parts[1].charAt(0) : '';
		return (first + second).toUpperCase();
	}

	function markDirty() {
		if (dirtyStatus) {
			dirtyStatus.textContent = 'Есть несохранённые изменения';
		}
	}

	function syncChips() {
		if (!titleInput) {
			return;
		}
		var tokens = titleInput.value
			.split(',')
			.map(function (item) {
				return item.trim().toLowerCase();
			})
			.filter(Boolean);

		titleChips.forEach(function (chip) {
			var label = (chip.getAttribute('data-hs-title-chip') || '').toLowerCase();
			var active = tokens.indexOf(label) !== -1;
			chip.classList.toggle('is-active', active);
			chip.setAttribute('aria-pressed', active ? 'true' : 'false');
		});
	}

	function setAvatarPreview(url) {
		var hasUrl = Boolean(url);
		if (avatarThumb) {
			avatarThumb.setAttribute('src', url || '');
			avatarThumb.hidden = !hasUrl;
		}
		if (avatarFallback) {
			avatarFallback.hidden = hasUrl;
		}
		if (previewAvatarImg) {
			previewAvatarImg.setAttribute('src', url || '');
			previewAvatarImg.hidden = !hasUrl;
		}
		if (previewAvatarInitials) {
			previewAvatarInitials.hidden = hasUrl;
		}
	}

	function syncPreview() {
		var displayName = nameInput && nameInput.value.trim() ? nameInput.value.trim() : defaultName;
		var title = titleInput ? titleInput.value.trim() : '';
		var bio = bioInput ? bioInput.value.trim() : '';
		var primaryUrl = socialUrlInput ? socialUrlInput.value.trim() : '';
		var ctaLabel = socialLabelInput && socialLabelInput.value.trim() ? socialLabelInput.value.trim() : defaultCta;
		var initials = computeInitials(displayName);

		if (bioCounter && bioInput) {
			var maxLen = bioInput.getAttribute('maxlength') || '600';
			bioCounter.textContent = String(bioInput.value.length) + ' / ' + maxLen;
		}

		if (previewName) {
			previewName.textContent = displayName;
		}
		if (avatarFallback) {
			avatarFallback.textContent = initials;
		}
		if (previewAvatarInitials) {
			previewAvatarInitials.textContent = initials;
		}
		if (previewTitle) {
			previewTitle.textContent = title;
			previewTitle.hidden = !title;
		}
		if (previewBio) {
			previewBio.textContent = bio;
			previewBio.hidden = !bio;
		}

		var hasCta = /^https:\/\/.+/i.test(primaryUrl);
		if (previewCta) {
			previewCta.textContent = ctaLabel;
			previewCta.setAttribute('href', hasCta ? primaryUrl : '#');
			previewCta.hidden = !hasCta;
		}

		var normalizedPrimary = primaryUrl.replace(/\/+$/, '').toLowerCase();
		var visibleExtras = 0;
		extraInputs.forEach(function (input) {
			var network = input.getAttribute('data-hs-extra-social');
			var linkEl = preview ? preview.querySelector('[data-hs-preview-social="' + network + '"]') : null;
			if (!linkEl) {
				return;
			}
			var val = input.value.trim();
			var isValid = /^https:\/\/.+/i.test(val) && val.replace(/\/+$/, '').toLowerCase() !== normalizedPrimary;
			linkEl.hidden = !isValid;
			if (isValid) {
				linkEl.setAttribute('href', val);
				visibleExtras += 1;
			}
		});

		if (previewSocials) {
			previewSocials.hidden = visibleExtras === 0;
		}
		if (previewActions) {
			previewActions.hidden = !hasCta && visibleExtras === 0;
		}

		var hasAvatar = avatarIdInput && parseInt(avatarIdInput.value, 10) > 0;
		var hasContent = Boolean(hasAvatar || title || bio || primaryUrl || visibleExtras > 0);
		var isEnabled = enabledInput ? enabledInput.checked : true;

		if (previewStatus) {
			previewStatus.className = 'hs-author-profile-admin__badge';
			if (isEnabled && hasContent) {
				previewStatus.classList.add('hs-author-profile-admin__badge--visible');
				previewStatus.textContent = 'Показывается под статьями';
			} else if (!isEnabled) {
				previewStatus.classList.add('hs-author-profile-admin__badge--hidden');
				previewStatus.textContent = 'Показ отключён';
			} else {
				previewStatus.classList.add('hs-author-profile-admin__badge--empty');
				previewStatus.textContent = 'Заполните хотя бы одно поле';
			}
		}

		syncChips();
	}

	titleChips.forEach(function (chip) {
		chip.addEventListener('click', function () {
			if (!titleInput) {
				return;
			}
			var label = chip.getAttribute('data-hs-title-chip') || '';
			var current = titleInput.value
				.split(',')
				.map(function (item) {
					return item.trim();
				})
				.filter(Boolean);
			var idx = current.findIndex(function (item) {
				return item.toLowerCase() === label.toLowerCase();
			});
			if (idx !== -1) {
				current.splice(idx, 1);
			} else {
				current.push(label);
			}
			var next = current.join(', ');
			var max = parseInt(titleInput.getAttribute('maxlength') || '80', 10);
			if (next.length <= max) {
				titleInput.value = next;
				markDirty();
				syncPreview();
			}
		});
	});

	[nameInput, titleInput, bioInput, socialUrlInput, socialLabelInput, enabledInput]
		.concat(extraInputs)
		.forEach(function (el) {
			if (!el) {
				return;
			}
			el.addEventListener('input', function () {
				markDirty();
				syncPreview();
			});
			el.addEventListener('change', function () {
				markDirty();
				syncPreview();
			});
		});

	var mediaFrame = null;
	if (avatarPickBtn && window.wp && window.wp.media) {
		avatarPickBtn.addEventListener('click', function () {
			if (!mediaFrame) {
				mediaFrame = window.wp.media({
					title: 'Выберите фото для публичного профиля',
					button: { text: 'Использовать фото' },
					library: { type: 'image' },
					multiple: false,
				});
				mediaFrame.on('select', function () {
					var attachment = mediaFrame.state().get('selection').first();
					if (!attachment) {
						return;
					}
					var data = attachment.toJSON();
					var thumbUrl =
						data.sizes && data.sizes.thumbnail
							? data.sizes.thumbnail.url
							: data.url || '';
					if (avatarIdInput) {
						avatarIdInput.value = String(data.id || 0);
					}
					setAvatarPreview(thumbUrl);
					if (avatarRemoveBtn) {
						avatarRemoveBtn.hidden = false;
					}
					markDirty();
					syncPreview();
				});
			}
			mediaFrame.open();
		});
	}

	if (avatarRemoveBtn) {
		avatarRemoveBtn.addEventListener('click', function () {
			if (avatarIdInput) {
				avatarIdInput.value = '0';
			}
			setAvatarPreview(initialAvatarUrl && !avatarIdInput ? initialAvatarUrl : '');
			avatarRemoveBtn.hidden = true;
			markDirty();
			syncPreview();
		});
	}

	syncPreview();
})();
