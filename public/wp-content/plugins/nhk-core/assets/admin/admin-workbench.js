(function () {
    'use strict';

    var aliases = {
        'system': 'nhk-migration-ledger-heading',
        'semantic-read': 'nhk-semantic-lookup-heading',
        'governance': 'nhk-proposal-lookup-heading',
        'video': 'nhk-proposal-composer-heading'
    };

    function focusHashTarget() {
        var hash = window.location.hash.replace(/^#/, '');
        if (!hash) return;

        var target = document.getElementById(hash) || document.getElementById(aliases[hash] || '');
        if (!target) return;

        target.setAttribute('tabindex', '-1');
        target.classList.add('nhk-admin-focus-target');
        target.focus({ preventScroll: true });
        target.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        target.addEventListener('blur', function cleanup() {
            target.classList.remove('nhk-admin-focus-target');
            target.removeAttribute('tabindex');
            target.removeEventListener('blur', cleanup);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', focusHashTarget);
    } else {
        focusHashTarget();
    }

    window.addEventListener('hashchange', focusHashTarget);

    function videoRelationWorkspace() {
        var form = document.getElementById('nhk-video-relation-form');
        if (!form) return;
        var nonce = window.nhkV3Admin && window.nhkV3Admin.nonce ? window.nhkV3Admin.nonce : '';
        var base = (window.nhkV3Admin && window.nhkV3Admin.root) || (window.location.origin + '/wp-json/');
        var contextButton = document.getElementById('nhk-video-context');
        var contextOutput = document.getElementById('nhk-video-context-result');
        var resultOutput = document.getElementById('nhk-video-relation-result');
        function request(url, options) {
            options = options || {};
            options.headers = Object.assign({'X-WP-Nonce': nonce, 'Content-Type': 'application/json'}, options.headers || {});
            return fetch(url, options).then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok) throw new Error((data.message || (data.data && data.data.message) || data.code || 'REQUEST_FAILED') + ' [' + (data.code || 'ADMIN_ERROR') + ']');
                    return data;
                });
            });
        }
        function showContext(data) {
            var video = data.video || {};
            var proposal = data.video_proposal || {};
            var provenance = data.provenance || {};
            contextOutput.innerHTML = '<p><strong>' + (video.title || 'Video') + '</strong> · ' + (video.platform || '') + ' / ' + (video.external_id || '') + '</p>' +
                '<p>Trạng thái canonical: <strong>' + (video.active ? 'active' : 'chưa active') + '</strong>; proposal: <code>' + (proposal.id || 'chưa xác định') + '</code> · ' + (proposal.state || 'BLOCKED') + '</p>' +
                (data.diagnostic ? '<p class="notice notice-warning"><code>' + data.diagnostic + '</code></p>' : '') +
                '<p>Predicate cố định: <code>' + data.predicate + '</code>; Evidence origin: <code>' + data.evidence_origin + '</code></p>' +
                '<p><strong>Evidence sẽ dùng:</strong> provenance <code>' + (provenance.platform || '') + '/' + (provenance.external_id || '') + '</code>, locator <code>' + (provenance.locator || '') + '</code>, visibility <code>' + (provenance.visibility || '') + '</code>.</p>';
            request(base + 'nhk/v1/graph/outgoing/video/' + encodeURIComponent(video.id) + '?predicate=about').then(function (graph) {
                var items = graph.items || [];
                if (items.length) contextOutput.innerHTML += '<p><strong>Relation hiện có:</strong> ' + items.map(function (item) { return '<code>' + item.target.type + ':' + item.target.key + '</code>'; }).join(', ') + '</p>';
                else contextOutput.innerHTML += '<p>Relation hiện có: chưa có.</p>';
            }).catch(function () {});
        }
        contextButton.addEventListener('click', function () {
            var id = String(document.getElementById('nhk-video-id').value || '').trim();
            contextOutput.textContent = 'Đang kiểm tra canonical Video và proposal...';
            request(base + 'nhk/v1/admin/video-relation/context/' + encodeURIComponent(id)).then(showContext).catch(function (error) { contextOutput.textContent = error.message; });
        });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            resultOutput.textContent = 'Đang resolve provenance và tạo proposal governed...';
            request(base + 'nhk/v1/admin/video-relation', {method: 'POST', body: JSON.stringify({
                video_id: document.getElementById('nhk-video-id').value.trim(),
                target_type: document.getElementById('nhk-video-target-type').value,
                target_id: document.getElementById('nhk-video-target-id').value.trim()
            })}).then(function (data) {
                resultOutput.textContent = JSON.stringify(data, null, 2) + '\nEvidence đã được resolve; tiếp tục Submit, Approve, Eligibility, Controlled Apply và đọc lại canonical Video.';
            }).catch(function (error) { resultOutput.textContent = error.message; });
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', videoRelationWorkspace);
    else videoRelationWorkspace();

    function workspaceSearch() {
        var forms = document.querySelectorAll('[data-nhk-search]');
        if (!forms.length) return;
        var base = (window.nhkV3Admin && window.nhkV3Admin.root) || (window.location.origin + '/wp-json/');
        forms.forEach(function (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                var query = String(new FormData(form).get('q') || '').trim();
                var workspace = form.getAttribute('data-nhk-search');
                var output = document.getElementById('nhk-' + workspace + '-results') || document.getElementById('nhk-content-results');
                if (!output) return;
                if (query.length < 2) { output.textContent = 'Nhập ít nhất 2 ký tự để tìm kiếm.'; return; }
                output.textContent = 'Đang tìm...';
                var domain = workspace === 'media' ? 'media' : workspace === 'knowledge' ? 'all' : 'all';
                fetch(base + 'nhk/v1/admin/workbench/search?q=' + encodeURIComponent(query) + '&domain=' + domain, {headers: {'X-WP-Nonce': (window.nhkV3Admin && window.nhkV3Admin.nonce) || ''}})
                    .then(function (response) { return response.json().then(function (data) { if (!response.ok) throw new Error(data.message || data.code || 'Không thể tìm kiếm.'); return data; }); })
                    .then(function (data) { renderSearchResults(output, workspace, data.groups || {}); })
                    .catch(function (error) { output.textContent = error.message; });
            });
        });
    }

    function renderSearchResults(output, workspace, groups) {
        output.textContent = '';
        var keys = workspace === 'media' ? ['media', 'videos'] : workspace === 'knowledge' ? ['entities', 'knowledge'] : ['posts', 'videos', 'entities', 'media', 'knowledge'];
        var count = 0;
        keys.forEach(function (key) {
            (groups[key] || []).forEach(function (item) {
                count++;
                var card = document.createElement('article');
                card.className = 'nhk-admin-result-card';
                var title = document.createElement('h3');
                title.textContent = item.title || item.name || 'Không có tiêu đề';
                card.appendChild(title);
                var meta = document.createElement('p');
                meta.textContent = [item.type || key, item.platform || '', item.external_id || ''].filter(Boolean).join(' · ');
                card.appendChild(meta);
                if (item.type === 'video' && item.id) {
                    var open = document.createElement('button'); open.type = 'button'; open.className = 'button button-secondary'; open.textContent = 'Mở chi tiết'; open.addEventListener('click', function () { loadVideoDetail(item.id); }); card.appendChild(open);
                } else if (item.type === 'media' && item.id) {
                    var mediaOpen = document.createElement('button'); mediaOpen.type = 'button'; mediaOpen.className = 'button button-secondary'; mediaOpen.textContent = 'Mở chi tiết'; mediaOpen.addEventListener('click', function () { loadMediaDetail(item.id); }); card.appendChild(mediaOpen);
                } else if (item.url) { var link = document.createElement('a'); link.href = item.url; link.textContent = 'Xem trên web'; link.target = '_blank'; link.rel = 'noopener'; card.appendChild(link); }
                output.appendChild(card);
            });
        });
        if (!count) { var empty = document.createElement('p'); empty.className = 'nhk-admin-empty'; empty.textContent = 'Không tìm thấy dữ liệu phù hợp hoặc runtime chưa khả dụng.'; output.appendChild(empty); }
    }

    function loadVideoDetail(id) {
        var output = document.getElementById('nhk-video-detail');
        if (!output) return;
        output.textContent = 'Đang tải Video canonical...';
        var base = (window.nhkV3Admin && window.nhkV3Admin.root) || (window.location.origin + '/wp-json/');
        fetch(base + 'nhk/v1/admin/workbench/video/' + encodeURIComponent(id), {headers: {'X-WP-Nonce': (window.nhkV3Admin && window.nhkV3Admin.nonce) || ''}})
            .then(function (response) { return response.json().then(function (data) { if (!response.ok) throw new Error(data.message || 'Không đọc được Video.'); return data; }); })
            .then(function (data) {
                var video = data.video || {}, metadata = data.metadata || {}, iframe = document.createElement('iframe'); iframe.width = '560'; iframe.height = '315'; iframe.loading = 'lazy'; iframe.title = video.title || 'Video YouTube'; iframe.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(video.external_id || ''); iframe.allowFullscreen = true;
                output.textContent = ''; output.appendChild(iframe);
                var title = document.createElement('h3'); title.textContent = video.title || 'Video'; output.appendChild(title);
                var meta = document.createElement('p'); meta.textContent = [video.platform, video.external_id, video.id, 'revision ' + video.revision].join(' · '); output.appendChild(meta);
                function block(label, value) { var section = document.createElement('section'); var heading = document.createElement('h4'); heading.textContent = label; section.appendChild(heading); var body = document.createElement('p'); body.textContent = value; section.appendChild(body); output.appendChild(section); }
                var editorial = metadata.editorial || {};
                block('Metadata', [editorial.title || video.title || '', editorial.summary || '', metadata.category && metadata.category.primary ? (metadata.category.primary.label || metadata.category.primary.key || '') : ''].filter(Boolean).join(' · ') || 'Chưa có metadata.');
                var relations = data.relations || [];
                block('Relation target', relations.length ? relations.map(function (item) { return [item.target_type, item.target_key, item.predicate].filter(Boolean).join(':'); }).join(', ') : 'Chưa có relation active được đọc từ Graph.');
                var evidence = data.evidence || [];
                block('Source / Claim / Evidence', evidence.length ? evidence.map(function (item) { return [item.source || item.source_id, item.claim || item.claim_id, item.evidence_id, item.relation].filter(Boolean).join(' · '); }).join('\n') : 'Chưa có Evidence chain được đọc lại.');
                var governance = data.governance || {};
                block('Governance', governance.state ? [governance.state, governance.eligible === true ? 'eligible' : governance.eligible === false ? 'blocked' : 'chưa kiểm tra', (governance.blockers || []).join(', ')].filter(Boolean).join(' · ') : 'Chưa có proposal Governance cho Video.');
                var projection = data.frontend_projection || {};
                block('Frontend projection', projection.eligible ? 'Hợp lệ · ' + (projection.path || 'đã sẵn sàng') : 'Chưa hợp lệ · ' + ((projection.blockers || []).join(', ') || 'chưa đủ điều kiện'));
                if (projection.eligible && projection.path) { var link = document.createElement('a'); link.className = 'button'; link.href = projection.path; link.textContent = 'Xem trên web'; output.appendChild(link); }
                if (video.url) { var source = document.createElement('a'); source.className = 'button button-secondary'; source.href = video.url; source.textContent = 'Mở nguồn gốc'; source.target = '_blank'; source.rel = 'noopener noreferrer'; output.appendChild(source); }
            }).catch(function (error) { output.textContent = error.message; });
    }

    function loadMediaDetail(id) {
        var output = document.getElementById('nhk-image-detail');
        if (!output) return;
        output.textContent = 'Đang tải Media canonical...';
        var base = (window.nhkV3Admin && window.nhkV3Admin.root) || (window.location.origin + '/wp-json/');
        fetch(base + 'nhk/v1/admin/workbench/media/' + encodeURIComponent(id), {headers: {'X-WP-Nonce': (window.nhkV3Admin && window.nhkV3Admin.nonce) || ''}})
            .then(function (response) { return response.json().then(function (data) { if (!response.ok) throw new Error(data.message || 'Không đọc được Media.'); return data; }); })
            .then(function (data) {
                var media = data.media || {};
                output.textContent = '';
                var title = document.createElement('h3'); title.textContent = media.title || 'Hình ảnh'; output.appendChild(title);
                var facts = document.createElement('p'); facts.textContent = [media.stable_key, media.readiness, 'revision ' + media.revision].filter(Boolean).join(' · '); output.appendChild(facts);
                var state = document.createElement('p'); state.textContent = 'Frontend: ' + (data.frontend_state || 'missing') + ' · Vai trò: ' + (data.semantic_role || 'chưa xác định') + ' · Sử dụng: ' + (data.usage_count || 0); output.appendChild(state);
                var usage = document.createElement('p'); usage.textContent = (data.usages || []).map(function (item) { return [item.role, item.endpoint_type, item.endpoint_key, item.alt].filter(Boolean).join(' · '); }).join('\n') || 'Chưa có usage.'; output.appendChild(usage);
                var provenance = document.createElement('p'); provenance.textContent = 'Provenance: ' + JSON.stringify(data.provenance || {}); output.appendChild(provenance);
            }).catch(function (error) { output.textContent = error.message; });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', workspaceSearch);
    else workspaceSearch();

    function videoMediaWorkspace() {
        var root = document.querySelector('[data-nhk-video-media-workspace]');
        if (!root) return;
        var list = document.getElementById('nhk-video-media-list');
        var panel = document.getElementById('nhk-video-media-panel');
        var base = (window.nhkV3Admin && window.nhkV3Admin.root) || (window.location.origin + '/wp-json/');
        var headers = {'X-WP-Nonce': (window.nhkV3Admin && window.nhkV3Admin.nonce) || ''};
        var currentStatus = 'all';
        var currentItems = [];
        function request(url, options) { return fetch(url, Object.assign({headers: headers}, options || {})).then(function (response) { return response.json().then(function (data) { if (!response.ok) throw new Error(data.message || data.code || 'Không thể đọc dữ liệu.'); return data; }); }); }
        function load(status) {
            currentStatus = status || 'all';
            list.textContent = 'Đang tải danh sách Video…';
            request(base + 'nhk/v1/admin/workbench/videos?status=' + encodeURIComponent(currentStatus)).then(function (data) { currentItems = data.items || []; render(data); }).catch(function (error) { list.textContent = error.message; });
        }
        function render(data) {
            list.textContent = '';
            (data.items || []).forEach(function (item) {
                var card = document.createElement('article'); card.className = 'nhk-admin-result-card nhk-video-media-card';
                if (item.thumbnail_url) { var image = document.createElement('img'); image.src = item.thumbnail_url; image.alt = item.title || 'Ảnh đại diện Video'; image.loading = 'lazy'; card.appendChild(image); }
                else { var placeholder = document.createElement('div'); placeholder.className = 'nhk-video-media-placeholder'; placeholder.textContent = 'Chưa có ảnh'; card.appendChild(placeholder); }
                var body = document.createElement('div'); var title = document.createElement('h3'); title.textContent = item.title; body.appendChild(title);
                var state = document.createElement('p'); state.textContent = item.thumbnail_status_label; body.appendChild(state);
                var update = document.createElement('button'); update.type = 'button'; update.className = 'button button-primary'; update.textContent = 'Cập nhật ảnh đại diện'; update.addEventListener('click', function () { openPanel(item); }); body.appendChild(update);
                if (item.public_url) { var web = document.createElement('a'); web.className = 'button'; web.href = item.public_url; web.target = '_blank'; web.rel = 'noopener'; web.textContent = 'Xem trên web'; body.appendChild(web); }
                if (item.url) { var source = document.createElement('a'); source.className = 'button button-secondary'; source.href = item.url; source.target = '_blank'; source.rel = 'noopener noreferrer'; source.textContent = 'Mở nguồn gốc'; body.appendChild(source); }
                card.appendChild(body); list.appendChild(card);
            });
            if (!currentItems.length) list.innerHTML = '<p class="nhk-admin-empty">Không có Video phù hợp với bộ lọc này.</p>';
        }
        function openPanel(item) {
            panel.hidden = false; panel.textContent = '';
            var heading = document.createElement('h3'); heading.textContent = 'Cập nhật ảnh đại diện · ' + item.title; panel.appendChild(heading);
            var current = document.createElement('p'); current.textContent = item.thumbnail_status_label + (item.thumbnail_url ? ' · Ảnh hiện tại đang được hiển thị.' : ''); panel.appendChild(current);
            var uploadLabel = document.createElement('label'); uploadLabel.textContent = 'Tải ảnh mới'; var upload = document.createElement('input'); upload.type = 'file'; upload.accept = 'image/jpeg,image/png,image/gif,image/webp'; uploadLabel.appendChild(upload); panel.appendChild(uploadLabel);
            var uploadButton = document.createElement('button'); uploadButton.type = 'button'; uploadButton.className = 'button button-primary'; uploadButton.textContent = 'Tải ảnh mới'; panel.appendChild(uploadButton);
            var searchLabel = document.createElement('label'); searchLabel.textContent = 'Chọn từ Media'; var search = document.createElement('input'); search.type = 'search'; search.placeholder = 'Tìm Media hiện có'; searchLabel.appendChild(search); panel.appendChild(searchLabel);
            var searchButton = document.createElement('button'); searchButton.type = 'button'; searchButton.className = 'button'; searchButton.textContent = 'Tìm Media'; panel.appendChild(searchButton);
            var results = document.createElement('div'); results.className = 'nhk-video-media-picker'; panel.appendChild(results);
            var remove = document.createElement('button'); remove.type = 'button'; remove.className = 'button-link-delete'; remove.textContent = 'Bỏ ảnh đại diện'; panel.appendChild(remove);
            var close = document.createElement('button'); close.type = 'button'; close.className = 'button-secondary'; close.textContent = 'Đóng'; close.addEventListener('click', function () { panel.hidden = true; }); panel.appendChild(close);
            function bind(mediaId) { panel.insertAdjacentHTML('beforeend', '<p class="nhk-admin-state">Đang bind qua Governance và đọc lại canonical…</p>'); request(base + 'nhk/v1/admin/media/usage', {method: 'POST', headers: Object.assign({'Content-Type': 'application/json'}, headers), body: JSON.stringify({idempotency_key: 'nhk-video-representative-' + item.id + '-' + Date.now(), operation: 'representative_bind', media: {id: mediaId}, target: {type: 'video', id: item.id}, role: 'representative', selection_source: 'USER_EXPLICIT', selection_policy: 'PINNED'})}).then(function () { panel.hidden = true; load(currentStatus); }).catch(function (error) { panel.insertAdjacentHTML('beforeend', '<p class="notice notice-error">' + error.message.replace(/</g, '&lt;') + '</p>'); }); }
            uploadButton.addEventListener('click', function () { if (!upload.files || !upload.files[0]) return; var data = new FormData(); data.append('files[]', upload.files[0]); data.append('idempotency_key', 'nhk-video-upload-' + item.id + '-' + Date.now()); data.append('metadata[description]', 'NHK V3 Video representative'); request(base + 'nhk/v1/admin/media/upload', {method: 'POST', headers: headers, body: data}).then(function (body) { var uploaded = body.items && body.items[0] ? body.items[0] : null; if (!uploaded || !uploaded.media_id) throw new Error('MEDIA_UPLOAD_READBACK_FAILED'); bind(uploaded.media_id); }).catch(function (error) { panel.insertAdjacentHTML('beforeend', '<p class="notice notice-error">' + error.message.replace(/</g, '&lt;') + '</p>'); }); });
            searchButton.addEventListener('click', function () { var query = search.value.trim(); if (query.length < 2) return; request(base + 'nhk/v1/admin/workbench/search?q=' + encodeURIComponent(query) + '&domain=media').then(function (data) { results.textContent = ''; (data.groups && data.groups.media || []).forEach(function (media) { var button = document.createElement('button'); button.type = 'button'; button.className = 'button'; button.textContent = media.title || media.name || 'Media'; button.addEventListener('click', function () { bind(media.id); }); results.appendChild(button); }); }).catch(function (error) { results.textContent = error.message; }); });
            remove.addEventListener('click', function () { if (!item.representative_usage_id || !item.representative_media_id || !window.confirm('Bỏ ảnh đại diện của Video này? Media và file sẽ được giữ lại.')) return; request(base + 'nhk/v1/admin/media/usage', {method: 'POST', headers: Object.assign({'Content-Type': 'application/json'}, headers), body: JSON.stringify({idempotency_key: 'nhk-video-remove-' + item.id + '-' + Date.now(), operation: 'remove', media: {id: item.representative_media_id}, target: {type: 'video', id: item.id}, role: 'representative', usage_id: item.representative_usage_id, expected_usage_revision: Number(item.representative_usage_revision || 1), selection_source: 'USER_EXPLICIT', selection_policy: 'PINNED'})}).then(function () { panel.hidden = true; load(currentStatus); }).catch(function (error) { panel.insertAdjacentHTML('beforeend', '<p class="notice notice-error">' + error.message.replace(/</g, '&lt;') + '</p>'); }); });
        }
        root.querySelectorAll('[data-nhk-video-filter]').forEach(function (button) { button.addEventListener('click', function () { root.querySelectorAll('[data-nhk-video-filter]').forEach(function (item) { item.classList.remove('is-active'); }); button.classList.add('is-active'); load(button.getAttribute('data-nhk-video-filter')); }); });
        load('missing');
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', videoMediaWorkspace);
    else videoMediaWorkspace();

    function governanceQueueControls() {
        var selectAll = document.querySelector('[data-nhk-select-all]');
        var form = document.querySelector('[data-nhk-governance-bulk-form]');
        if (selectAll) {
            selectAll.addEventListener('change', function () {
                document.querySelectorAll('[data-nhk-queue-item]').forEach(function (item) { item.checked = selectAll.checked; });
            });
        }
        if (form) {
            form.addEventListener('submit', function (event) {
                var action = form.querySelector('[name="bulk_action"]');
                var selected = form.querySelectorAll('[data-nhk-queue-item]:checked').length;
                if (!action || !action.value || !selected || !window.confirm('Áp dụng thao tác cho ' + selected + ' Proposal đã chọn?')) event.preventDefault();
            });
        }
        var result = document.querySelector('[data-nhk-governance-result]');
        if (result) { result.focus(); result.setAttribute('aria-live', 'polite'); }
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', governanceQueueControls);
    else governanceQueueControls();

    function mediaUsageWorkspace() {
        var usageForm = document.getElementById('nhk-media-usage-form');
        var uploadForm = document.getElementById('nhk-media-upload-form');
        var output = document.getElementById('nhk-media-usage-result');
        if (!usageForm || !output) return;
        var config = window.nhkV3Admin || {};
        var base = config.root || (window.location.origin + '/wp-json/');
        var headers = {'X-WP-Nonce': config.nonce || ''};
        function show(value) { output.textContent = typeof value === 'string' ? value : JSON.stringify(value, null, 2); }
        if (uploadForm) uploadForm.addEventListener('submit', function (event) {
            event.preventDefault();
            var data = new FormData(uploadForm);
            data.append('idempotency_key', 'nhk-admin-media-' + Date.now());
            data.append('metadata[description]', 'NHK V3 Media upload');
            show('Đang upload qua Media/Asset canonical...');
            fetch(base + 'nhk/v1/admin/media/upload', {method: 'POST', headers: headers, body: data}).then(function (response) {
                return response.json().then(function (body) { if (!response.ok) throw new Error(body.message || body.code || 'UPLOAD_FAILED'); return body; });
            }).then(function (body) {
                var item = body.items && body.items[0] ? body.items[0] : null;
                if (item && item.media_id) document.getElementById('nhk-media-usage-media').value = item.media_id;
                show(body);
            }).catch(function (error) { show(error.message); });
        });
        usageForm.addEventListener('submit', function (event) {
            event.preventDefault();
            var type = document.getElementById('nhk-media-usage-target-type').value;
            var targetId = document.getElementById('nhk-media-usage-target-id').value.trim();
            var body = {
                idempotency_key: 'nhk-admin-usage-' + Date.now(),
                operation: document.getElementById('nhk-media-usage-operation').value,
                media: {id: document.getElementById('nhk-media-usage-media').value.trim()},
                target: {type: type},
                role: document.getElementById('nhk-media-usage-role').value,
                placement_key: document.getElementById('nhk-media-usage-role').value,
                selection_source: 'USER_EXPLICIT', selection_policy: 'PINNED'
            };
            if (type === 'wp_post') body.target.post_id = Number(targetId); else body.target.id = targetId;
            var usageId = document.getElementById('nhk-media-usage-id').value.trim();
            var revision = document.getElementById('nhk-media-usage-revision').value;
            if (usageId) body.usage_id = usageId;
            if (revision) body.expected_usage_revision = Number(revision);
            show('Đang tạo Proposal và chạy Governance policy...');
            fetch(base + 'nhk/v1/admin/media/usage', {method: 'POST', headers: Object.assign({'Content-Type': 'application/json'}, headers), body: JSON.stringify(body)}).then(function (response) {
                return response.json().then(function (result) { if (!response.ok) throw new Error(result.message || result.code || 'MEDIA_USAGE_FAILED'); return result; });
            }).then(show).catch(function (error) { show(error.message); });
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mediaUsageWorkspace);
    else mediaUsageWorkspace();

    function specimenComposer() {
        var editor = document.querySelector('[data-nhk-specimen-editor]');
        if (!editor) return;
        var config = window.nhkV3Admin || {};
        if (!config.root || !config.nonce) return;
        var status = editor.querySelector('[data-specimen-result]');
        var receipts = editor.querySelector('[data-specimen-receipts]');
        var specimenId = editor.dataset.specimenId;
        var actions = new Map();

        async function request(path, body) {
            var headers = {'X-WP-Nonce': config.nonce};
            var options = {headers: headers};
            if (body) {
                options.method = 'POST';
                if (body instanceof FormData) options.body = body;
                else {
                    headers['Content-Type'] = 'application/json';
                    options.body = JSON.stringify(body);
                }
            }
            var response = await fetch(config.root + 'nhk/v1/admin/' + path, options);
            var result = await response.json();
            if (!response.ok) throw new Error(result.message || 'Máy chủ không xử lý được thao tác này.');
            return result;
        }

        function run(form, busy, task) {
            form.addEventListener('submit', async function (event) {
                event.preventDefault();
                if (editor.hasAttribute('aria-busy')) return;
                editor.setAttribute('aria-busy', 'true');
                status.textContent = busy;
                try {
                    await task(form);
                } catch (error) {
                    status.textContent = error.message || 'Không xác minh được kết quả.';
                } finally {
                    editor.removeAttribute('aria-busy');
                }
            });
        }

        function fillPicker(type, rows) {
            var picker = editor.querySelector('[data-specimen-bind="' + type + '"]');
            var options = picker.elements.entity;
            options.replaceChildren(new Option('Chọn từ kết quả', ''));
            for (var row of rows) {
                if (!row.id || !row.title) continue;
                options.add(new Option(row.title, row.id));
            }
            options.value = options.length === 2 ? options.options[1].value : '';
            picker.hidden = options.length < 2;
        }

        function showReceipt(result, kind) {
            var state = result.proposal_state || result.state;
            var id = result.proposal_id;
            if (!id) throw new Error('Chưa nhận được mã đề xuất.');
            if (state === 'applied') status.textContent = kind + ' đã được gắn. Tải lại trang để xem.';
            else if (state === 'submitted' || state === 'approved') status.textContent = kind + ' đã gửi duyệt.';
            else if (state === 'draft') status.textContent = 'Đã tạo đề xuất gắn ' + kind.toLowerCase() + '. Mở để gửi duyệt.';
            else status.textContent = 'Đã nhận đề xuất nhưng chưa xác minh được việc áp dụng.';
            var url = new URL(editor.dataset.queueUrl);
            url.searchParams.set('search', id);
            var item = document.createElement('li');
            var link = document.createElement('a');
            link.href = url.href;
            link.textContent = 'Xem đề xuất ' + kind.toLowerCase() + ' trong hàng đợi';
            item.append(link);
            receipts.prepend(item);
        }

        editor.querySelectorAll('[data-specimen-search]').forEach(function (form) {
            run(form, 'Đang tìm…', async function () {
                var type = form.dataset.specimenSearch;
                fillPicker(type, []);
                var parameters = new URLSearchParams({domain: type, q: form.elements.query.value.trim()});
                var result = await request('workbench/search?' + parameters);
                var rows = type === 'media'
                    ? (result.groups?.media || []).filter(function (row) { return row.public_state === 'public' && !row.placeholder; })
                    : (result.groups?.videos || []).filter(function (row) { return row.active; });
                fillPicker(type, rows);
                status.textContent = rows.length ? 'Chọn một kết quả để gắn vào hiện vật.' : 'Không tìm thấy kết quả phù hợp.';
            });
        });

        var upload = editor.querySelector('[data-specimen-upload]');
        if (upload) {
            var batchKey = '';
            upload.elements['files[]'].addEventListener('change', function () { batchKey = ''; });
            run(upload, 'Đang tải ảnh…', async function (form) {
                var files = Array.from(form.elements['files[]'].files);
                if (files.length < 1 || files.length > 20) throw new Error('Chọn từ 1 đến 20 ảnh.');
                if (!batchKey) batchKey = 'specimen-upload-' + crypto.randomUUID();
                var body = new FormData();
                body.append('idempotency_key', batchKey);
                files.forEach(function (file, index) {
                    body.append('files[]', file);
                    body.append('items[' + index + '][title]', editor.dataset.specimenName + ' – ' + file.name);
                });
                var result = await request('media/upload', body);
                var rows = (result.items || []).filter(function (item) {
                    return item.media_id && item.attachment_readback_status === 'verified';
                }).map(function (item) {
                    return {id: item.media_id, title: item.original_filename || item.filename};
                });
                fillPicker('media', rows);
                if (!rows.length) {
                    throw new Error(result.errors?.[0]?.code || 'Ảnh chưa được xác minh sau khi tải.');
                }
                status.textContent = 'Đã tải ' + rows.length + ' ảnh.' + (result.failed ? ' Có ' + result.failed + ' tệp lỗi.' : '') +
                    ' Chọn ảnh và cách hiển thị để gắn vào hiện vật.';
                if (!result.failed) form.reset();
            });
        }

        editor.querySelectorAll('[data-specimen-bind]').forEach(function (form) {
            run(form, 'Đang gửi…', async function () {
                var id = form.elements.entity.value;
                if (!id) throw new Error('Hãy chọn một kết quả.');
                if (form.dataset.specimenBind === 'video') {
                    showReceipt(await request('video-relation', {video_id: id, target_id: specimenId, target_type: 'specimen'}), 'Video');
                    return;
                }
                var role = form.elements.role.value;
                var cover = role === 'representative';
                if (cover && editor.dataset.coverMedia === id) {
                    status.textContent = 'Ảnh này đang là ảnh đại diện.';
                    return;
                }
                var replacement = cover && editor.dataset.coverUsage !== '';
                var key = id + ':' + role;
                if (!actions.has(key)) actions.set(key, 'specimen-media-' + crypto.randomUUID());
                var body = {
                    idempotency_key: actions.get(key),
                    operation: replacement ? 'replace' : 'add',
                    media: {id: id},
                    target: {type: 'specimen', id: specimenId},
                    role: role,
                    target_revision: Number(editor.dataset.specimenRevision),
                    placement_key: cover ? (editor.dataset.coverPlacement || role) : 'specimen-photo:' + id,
                    selection_source: 'USER_EXPLICIT',
                    selection_policy: 'PINNED'
                };
                if (replacement) {
                    body.usage_id = editor.dataset.coverUsage;
                    body.expected_usage_revision = Number(editor.dataset.coverRevision);
                }
                var result = await request('media/usage', body);
                showReceipt(result, 'Ảnh');
                if (cover && result.proposal_state === 'applied') {
                    form.elements.role.querySelector('option[value="representative"]').disabled = true;
                    status.textContent = 'Ảnh đại diện đã đổi. Tải lại trang trước khi đổi tiếp.';
                }
            });
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', specimenComposer);
    else specimenComposer();

    function homeHeroWorkspace() {
        var root = document.querySelector('[data-nhk-hero-config]');
        if (!root) return;
        var slots = root.querySelector('[data-nhk-hero-slots]');
        var add = root.querySelector('[data-hero-add]');
        var addButton = root.querySelector('[data-hero-add-button]');
        var status = root.querySelector('[data-nhk-hero-status]');
        var dragged = null;
        function refresh() {
            var count = slots.querySelectorAll('[data-hero-id]').length;
            status.innerHTML = 'Manual: <strong>' + count + '</strong> ảnh · Auto fallback: <strong>' + (5 - count) + '</strong> ảnh';
        }
        function bind(slot) {
            slot.addEventListener('dragstart', function () { dragged = slot; slot.classList.add('is-dragging'); });
            slot.addEventListener('dragend', function () { slot.classList.remove('is-dragging'); dragged = null; });
            slot.addEventListener('dragover', function (event) {
                event.preventDefault();
                if (dragged && dragged !== slot) slots.insertBefore(dragged, slot);
            });
            var remove = slot.querySelector('[data-hero-remove]');
            if (remove) remove.addEventListener('click', function () { slot.remove(); refresh(); });
        }
        slots.querySelectorAll('[data-hero-id]').forEach(bind);
        if (addButton) addButton.addEventListener('click', function () {
            var id = add.value;
            if (!id || slots.querySelectorAll('[data-hero-id]').length >= 5) return;
            var option = add.options[add.selectedIndex];
            var slot = document.createElement('li');
            slot.className = 'nhk-hero-slot';
            slot.draggable = true;
            slot.setAttribute('data-hero-id', id);
            slot.innerHTML = '<span><strong>' + option.textContent.replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</strong><small>' + id + '</small></span><input type="hidden" name="media_ids[]" value="' + id.replace(/"/g, '&quot;') + '"><button type="button" class="button-link-delete" data-hero-remove>Xóa</button>';
            slots.appendChild(slot);
            option.remove();
            add.selectedIndex = 0;
            bind(slot);
            refresh();
        });
        refresh();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', homeHeroWorkspace);
    else homeHeroWorkspace();
}());
