(function () {
    'use strict';

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const jsonHeaders = { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'Content-Type': 'application/json' };

    const message = (type, text) => {
        if (typeof window.saxToast === 'function') window.saxToast(type, text);
        else window.alert(text);
    };

    const responseJson = async response => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const validation = data.errors ? Object.values(data.errors).flat()[0] : null;
            throw new Error(validation || data.message || 'Não foi possível concluir a operação.');
        }
        return data;
    };

    const saveLink = document.querySelector('[data-save-exclusive-link]');
    if (saveLink) {
        const form = saveLink.form;
        const input = form.elements.banner9_link;
        const status = form.querySelector('[data-exclusive-link-status]');
        const activeLink = form.closest('.banner-admin-card').querySelector('.banner-active-link');
        const submit = form.querySelector('[type="submit"]');

        input.addEventListener('input', () => { status.textContent = ''; });
        input.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                saveLink.click();
            }
        });
        saveLink.addEventListener('click', async () => {
            saveLink.disabled = submit.disabled = input.readOnly = true;
            status.classList.remove('text-danger');
            status.textContent = 'Salvando...';
            try {
                const data = await responseJson(await fetch(form.action, {
                    method: 'PUT',
                    headers: jsonHeaders,
                    body: JSON.stringify({ link_only: true, banner9_link: input.value })
                }));
                if (typeof data.link !== 'string') throw new Error('Não foi possível confirmar o link.');
                input.value = data.link;
                activeLink.href = data.link || '#';
                activeLink.classList.toggle('d-none', !data.link);
                activeLink.classList.toggle('d-inline-flex', !!data.link);
                status.textContent = data.link ? 'Link salvo.' : 'Link removido.';
            } catch (error) {
                status.classList.add('text-danger');
                status.textContent = error.message;
            } finally {
                saveLink.disabled = submit.disabled = input.readOnly = false;
            }
        });
    }

    document.querySelectorAll('[data-home-banner-manager]').forEach(manager => {
        const input = manager.querySelector('[data-banner-input]');
        const dropzone = manager.querySelector('[data-banner-dropzone]');
        const list = manager.querySelector('[data-banner-list]');
        const status = manager.querySelector('[data-upload-status]');
        let dragged = null;
        let reorderTimer = null;

        const refreshState = () => {
            const items = [...list.querySelectorAll('.home-banner-item')];
            list.classList.toggle('is-empty', items.length === 0);
            items.forEach((item, index) => {
                const order = item.querySelector('.home-banner-item__order b');
                if (order) order.textContent = String(index + 1).padStart(2, '0');
            });
        };

        const saveOrder = () => {
            clearTimeout(reorderTimer);
            reorderTimer = setTimeout(async () => {
                try {
                    await responseJson(await fetch(manager.dataset.reorderUrl, {
                        method: 'PUT',
                        headers: jsonHeaders,
                        body: JSON.stringify({ items: [...list.querySelectorAll('.home-banner-item')].map(item => item.dataset.bannerId) })
                    }));
                    message('success', 'Nova ordem salva.');
                } catch (error) {
                    message('error', error.message);
                }
            }, 250);
        };

        const bindItem = item => {
            const link = item.querySelector('[data-banner-link]');
            const active = item.querySelector('[data-banner-active]');
            const saveState = item.querySelector('[data-save-state]');
            const copyFields = [...item.querySelectorAll('[data-banner-copy-field]')];
            const imageInputs = [...item.querySelectorAll('[data-banner-image]')];
            const desktopPreview = item.querySelector('[data-banner-preview]');
            const mobilePreview = item.querySelector('[data-banner-mobile-preview]');
            const mobileRemove = item.querySelector('[data-banner-mobile-remove]');
            let saveTimer = null;

            const saveImage = async input => {
                const file = input.files?.[0];
                if (!file) return;

                const body = new FormData();
                body.append(input.dataset.bannerImage, file);
                item.classList.add('is-busy');

                try {
                    const data = await responseJson(await fetch(item.dataset.imagesUrl, {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                        body
                    }));
                    if (desktopPreview) desktopPreview.src = data.item.image_url;
                    if (mobilePreview) mobilePreview.src = data.item.mobile_image_url;
                    if (mobileRemove) mobileRemove.classList.toggle('d-none', !data.item.has_mobile_image);
                    message('success', data.message);
                } catch (error) {
                    message('error', error.message);
                } finally {
                    input.value = '';
                    item.classList.remove('is-busy');
                }
            };

            const save = () => {
                clearTimeout(saveTimer);
                saveTimer = setTimeout(async () => {
                    saveState.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
                    try {
                        const copy = Object.fromEntries(copyFields.map(field => [field.dataset.bannerCopyField, field.value.trim()]));
                        await responseJson(await fetch(item.dataset.updateUrl, {
                            method: 'PATCH',
                            headers: jsonHeaders,
                            body: JSON.stringify({ link: link.value.trim(), is_active: active.checked, ...copy })
                        }));
                        saveState.innerHTML = '<i class="fa-solid fa-check"></i>';
                        setTimeout(() => { saveState.textContent = ''; }, 1800);
                    } catch (error) {
                        saveState.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i>';
                        message('error', error.message);
                    }
                }, 450);
            };

            link.addEventListener('input', save);
            link.addEventListener('blur', save);
            active.addEventListener('change', save);
            copyFields.forEach(field => {
                field.addEventListener('input', save);
                field.addEventListener('blur', save);
            });
            imageInputs.forEach(input => input.addEventListener('change', () => saveImage(input)));

            if (mobileRemove) {
                mobileRemove.addEventListener('click', async () => {
                    item.classList.add('is-busy');
                    const body = new FormData();
                    body.append('remove_mobile_image', '1');
                    try {
                        const data = await responseJson(await fetch(item.dataset.imagesUrl, {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                            body
                        }));
                        if (mobilePreview) mobilePreview.src = data.item.image_url;
                        mobileRemove.classList.add('d-none');
                        message('success', 'Versão mobile removida. O desktop será usado como fallback.');
                    } catch (error) {
                        message('error', error.message);
                    } finally {
                        item.classList.remove('is-busy');
                    }
                });
            }

            item.querySelector('[data-banner-delete]').addEventListener('click', async () => {
                if (!window.confirm('Remover este banner da home?')) return;
                item.classList.add('is-busy');
                try {
                    const data = await responseJson(await fetch(item.dataset.deleteUrl, {
                        method: 'DELETE', headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
                    }));
                    item.remove();
                    refreshState();
                    message('success', data.message);
                } catch (error) {
                    item.classList.remove('is-busy');
                    message('error', error.message);
                }
            });

            item.addEventListener('dragstart', () => {
                dragged = item;
                item.classList.add('is-dragging');
            });
            item.addEventListener('dragend', () => {
                item.classList.remove('is-dragging');
                dragged = null;
                refreshState();
                saveOrder();
            });
        };

        const makeItem = data => {
            const item = document.createElement('article');
            item.className = 'home-banner-item';
            item.draggable = true;
            item.dataset.bannerId = data.id;
            item.dataset.updateUrl = data.update_url;
            item.dataset.imagesUrl = data.images_url;
            item.dataset.deleteUrl = data.delete_url;

            const media = document.createElement('div');
            media.className = 'home-banner-item__media';
            const image = document.createElement('img');
            image.src = data.image_url;
            image.alt = 'Novo banner';
            image.dataset.bannerPreview = '';
            media.append(image);
            const order = document.createElement('span');
            order.className = 'home-banner-item__order';
            order.innerHTML = '<i class="fa-solid fa-grip-vertical"></i> <b>00</b>';
            media.append(order);

            const body = document.createElement('div');
            body.className = 'home-banner-item__body';
            body.innerHTML = `<div class="home-banner-item__responsive-media"><label class="home-banner-image-control"><span><i class="fa-solid fa-desktop"></i> Desktop <small>imagem horizontal</small></span><input type="file" accept="image/jpeg,image/png,image/webp,image/avif" data-banner-image="desktop_image"><strong>Alterar imagem</strong></label><label class="home-banner-image-control"><span><i class="fa-solid fa-mobile-screen"></i> Mobile <small>1080 × 1350 px</small></span><img src="${data.mobile_image_url}" alt="Prévia mobile" data-banner-mobile-preview><input type="file" accept="image/jpeg,image/png,image/webp,image/avif" data-banner-image="mobile_image"><strong>Adicionar imagem</strong></label><button type="button" class="home-banner-mobile-remove d-none" data-banner-mobile-remove><i class="fa-solid fa-rotate-left"></i> Usar desktop no mobile</button></div><label>Link deste banner</label><div class="home-banner-item__link"><i class="fa-solid fa-link"></i><input type="text" placeholder="https://... ou /categorias/..." data-banner-link><span class="home-banner-save-state" data-save-state></span></div>`;
            if (manager.dataset.group === 'main') {
                const languages = [['pt', 'Português'], ['en', 'English'], ['es', 'Español']];
                const fields = languages.map(([code, label]) => `<fieldset><legend>${label}</legend><label>Título</label><input type="text" maxlength="160" data-banner-copy-field="title_${code}"><label>Descrição</label><textarea rows="3" maxlength="600" data-banner-copy-field="description_${code}"></textarea></fieldset>`).join('');
                body.insertAdjacentHTML('beforeend', `<details class="home-banner-copy"><summary><span><i class="fa-solid fa-language"></i> Título e descrição deste slide</span><i class="fa-solid fa-chevron-down"></i></summary><div class="home-banner-copy__languages">${fields}</div></details>`);
            }
            body.insertAdjacentHTML('beforeend', '<div class="home-banner-item__actions"><label class="home-banner-toggle"><input type="checkbox" data-banner-active checked><span></span> Exibir no site</label><button type="button" data-banner-delete><i class="fa-solid fa-trash"></i> Remover</button></div>');
            item.append(media, body);
            bindItem(item);
            return item;
        };

        list.querySelectorAll('.home-banner-item').forEach(bindItem);
        list.addEventListener('dragover', event => {
            event.preventDefault();
            if (!dragged) return;
            const siblings = [...list.querySelectorAll('.home-banner-item:not(.is-dragging)')];
            const next = siblings.find(sibling => event.clientY <= sibling.getBoundingClientRect().top + sibling.offsetHeight / 2);
            list.insertBefore(dragged, next || list.querySelector('[data-banner-empty]'));
        });

        ['dragenter', 'dragover'].forEach(name => dropzone.addEventListener(name, event => {
            event.preventDefault();
            dropzone.classList.add('is-dragging');
        }));
        ['dragleave', 'drop'].forEach(name => dropzone.addEventListener(name, () => dropzone.classList.remove('is-dragging')));

        input.addEventListener('change', async () => {
            const files = [...input.files];
            if (!files.length) return;
            status.textContent = `Enviando ${files.length} imagem(ns)...`;
            dropzone.classList.add('is-uploading');
            const body = new FormData();
            files.forEach(file => body.append('images[]', file));

            try {
                const data = await responseJson(await fetch(manager.dataset.uploadUrl, {
                    method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }, body
                }));
                data.items.forEach(item => list.insertBefore(makeItem(item), list.querySelector('[data-banner-empty]')));
                refreshState();
                status.textContent = data.message;
                message('success', data.message);
            } catch (error) {
                status.textContent = 'Falha no envio. Selecione novamente para tentar.';
                message('error', error.message);
            } finally {
                input.value = '';
                dropzone.classList.remove('is-uploading');
            }
        });

        refreshState();
    });
})();
