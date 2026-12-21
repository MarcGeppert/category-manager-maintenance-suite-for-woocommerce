jQuery(function ($) {
  'use strict';

  var cfg = window.wdgCmsConfig || {};
  var i18n = cfg.i18n || {};
  var toastTimer = null;
  var readCache = new Map();
  var pendingReads = new Map();
  var readGeneration = 0;
  var readBytes = 0;

  function clearExplorerReads() {
    readCache.clear();
    pendingReads.clear();
    readBytes = 0;
    readGeneration++;
  }
  // Only short-lived, page-local tree responses; nothing persists between users or tabs.
  $(window).on('focus', clearExplorerReads);

  function post(action, data) {
    var readable = action === 'wdg_cms_exp_tree' || action === 'wdg_cms_exp_node';
    var mutation = /^wdg_cms_exp_(create|rename|delete|merge|move|prod_unlink|prod_move|recount)$/.test(action);
    if (mutation) clearExplorerReads();
    var key = action + JSON.stringify(data || {});
    var generation = readGeneration;
    var cached = readCache.get(key);
    if (readable && cached && Date.now() - cached.at < 30000) {
      return $.Deferred().resolve(JSON.parse(cached.json)).promise();
    }
    if (readable && pendingReads.has(key)) return pendingReads.get(key);
    var request = $.post(cfg.ajaxUrl, $.extend({ action: action, nonce: cfg.nonce }, data || {}))
      .fail(function (xhr) {
        var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.msg) || i18n.errorGeneric;
        showToast(msg, true);
        $('#wdg-del-prog, #wdg-merge-prog').text(msg);
        $('#wdg-prog-footer').prop('hidden', false);
      });
    if (readable) {
      pendingReads.set(key, request);
      request.done(function (r) {
        if (generation !== readGeneration || !r || !r.success) return;
        var json = JSON.stringify(r);
        if (json.length > 500000) return;
        if (readCache.has(key)) readBytes -= readCache.get(key).json.length;
        readCache.delete(key);
        readCache.set(key, { at: Date.now(), json: json });
        readBytes += json.length;
        while (readCache.size > 40 || readBytes > 2000000) {
          var first = readCache.keys().next().value;
          readBytes -= readCache.get(first).json.length;
          readCache.delete(first);
        }
      }).always(function () {
        if (pendingReads.get(key) === request) pendingReads.delete(key);
      });
    }
    if (mutation) request.always(clearExplorerReads);
    return request;
  }

  function esc(str) {
    return $('<div>').text(String(str == null ? '' : str)).html();
  }

  function fmt(template) {
    var out = String(template || '');
    for (var i = 1; i < arguments.length; i++) {
      out = out.replace('%' + i + '$d', String(arguments[i]));
      out = out.replace('%' + i + '$s', String(arguments[i]));
      out = out.replace('%d', String(arguments[i]));
      out = out.replace('%s', String(arguments[i]));
    }
    return out;
  }

  function showToast(msg, isError) {
    var $t = $('#wdg-cms-toast');
    if (!$t.length) return;
    clearTimeout(toastTimer);
    $t.toggleClass('is-error', !!isError).text(msg).prop('hidden', false);
    toastTimer = setTimeout(function () {
      $t.prop('hidden', true);
    }, 5500);
  }

  function closeModal() {
    $('.wdg-cms-modal').remove();
    $(document).off('keydown.wdgcmsmodal click.wdgcmspick');
  }

  function openModal(bodyHtml, okLabel, onOk, isDanger) {
    closeModal();
    var $m = $(
      '<div class="wdg-cms-modal" role="dialog" aria-modal="true">' +
        '<div class="wdg-cms-modal-card">' +
          bodyHtml +
          '<div class="wdg-cms-modal-footer">' +
            '<button type="button" class="button" id="wdg-modal-cancel">' + esc(i18n.cancel || 'Cancel') + '</button>' +
            '<button type="button" class="button ' + (isDanger ? 'wdg-cms-danger' : 'button-primary') + '" id="wdg-modal-ok">' + esc(okLabel || i18n.confirm || 'Confirm') + '</button>' +
          '</div>' +
        '</div>' +
      '</div>'
    );
    $('body').append($m);
    $m.on('click', '#wdg-modal-cancel', closeModal);
    $m.on('click', '#wdg-modal-ok', onOk);
    $(document).on('keydown.wdgcmsmodal', function (e) {
      if (e.key === 'Escape') closeModal();
    });
  }

  function pickerMarkup(id) {
    return (
      '<div class="wdg-cms-picker-wrap">' +
        '<input type="search" id="' + esc(id) + '" class="regular-text" placeholder="' + esc(i18n.searchPlaceholder || 'Search…') + '" autocomplete="off" />' +
        '<div id="' + esc(id) + '-drop" class="wdg-cms-jump-results" hidden></div>' +
        '<div id="' + esc(id) + '-chosen" class="wdg-cms-muted" style="margin-top:6px;font-weight:600"></div>' +
      '</div>'
    );
  }

  function wireAjaxPicker(id, excludeId, blockedIds) {
    var $inp = $('#' + id);
    var $drop = $('#' + id + '-drop');
    var timer = null;
    var blockedSet = {};
    (blockedIds || []).forEach(function (x) { blockedSet[String(x)] = true; });

    function runSearch() {
      var q = $.trim($inp.val());
      post('wdg_cms_exp_search', { q: q, exclude: excludeId || 0, limit: 35 }).done(function (r) {
        if (!r || !r.success) return;
        var hits = (r.data || []).filter(function (c) { return !blockedSet[String(c.id)]; });
        if (!hits.length) {
          $drop.html('<div class="wdg-cms-jump-item">' + esc(i18n.noMatches || 'No matches.') + '</div>').prop('hidden', false);
          return;
        }
        $drop.html(
          hits.map(function (c) {
            return '<button type="button" class="wdg-cms-jump-item" data-id="' + c.id + '">' + esc(c.path) + ' <span class="wdg-cms-muted">(#' + c.id + ')</span></button>';
          }).join('')
        ).prop('hidden', false);
      });
    }

    $inp.on('focus', runSearch).on('input', function () {
      clearTimeout(timer);
      timer = setTimeout(runSearch, 200);
    });
    $drop.on('mousedown', '.wdg-cms-jump-item', function (e) {
      e.preventDefault();
      var cid = $(this).data('id');
      if (!cid) return;
      $inp.data('value', cid).val('');
      $('#' + id + '-chosen').text((i18n.selectedLabel || 'Selected:') + ' ' + $(this).text());
      $drop.prop('hidden', true);
    });
    $(document).off('click.wdgcmspick').on('click.wdgcmspick', function (e) {
      if (!$(e.target).closest('.wdg-cms-picker-wrap').length) $drop.prop('hidden', true);
    });
  }

  // =========================================================================
  // TAB 1: CATEGORY TREE EXPLORER
  // =========================================================================
  if (cfg.tab === 'explorer' && $('#wdg-exp-tree').length) {
    var CUR_ID = 0;
    var CUR_PARENT = 0;
    var CUR_NODE = null;
    var CUR_CHILDREN = {};
    var KIDSEL = {};
    var PRODSEL = {};
    var PROD_CTX = 0;
    var THUMBCACHE = {};
    var detailRequest = 0;
    var productRequest = 0;
    var $thumbBox = null;
    var thumbTimer = null;

    function countsHtml(n) {
      return '<span class="cnt">' + n.pub + '</span>' + (n.draft > 0 ? ' / <span class="dr">' + n.draft + '</span>' : '');
    }

    function nodeLi(n) {
      var tog = n.has_children ? '<span class="wdg-cms-toggle">▶</span>' : '<span class="wdg-cms-toggle"></span>';
      var cls = 'wdg-cms-node' + (n.is_leaf ? ' is-leaf' : '');
      var badge = n.badge ? '<span class="wdg-cms-badge">' + esc(n.badge) + '</span> ' : '';
      return $('<li>').append(
        '<div class="' + cls + '" data-id="' + n.id + '">' +
          tog + badge + '<span class="nm">' + esc(n.name) + '</span> ' + countsHtml(n) +
        '</div>'
      );
    }

    function loadTree() {
      post('wdg_cms_exp_tree', {}).done(function (r) {
        if (!r || !r.success) return;
        var $t = $('#wdg-exp-tree').empty();
        var $ul = $('<ul>').appendTo($t);
        r.data.forEach(function (n) { $ul.append(nodeLi(n)); });
      });
    }

    function findLi(id) {
      var $n = $('#wdg-exp-tree .wdg-cms-node').filter(function () {
        return String($(this).data('id')) === String(id);
      }).first();
      return $n.length ? $n.closest('li') : $();
    }

    function selectInTree(id) {
      var $n = $('#wdg-exp-tree .wdg-cms-node').filter(function () {
        return String($(this).data('id')) === String(id);
      }).first();
      if ($n.length) {
        $('.wdg-cms-node').removeClass('sel');
        $n.addClass('sel');
      }
    }

    function refreshBranch(parentId, cb) {
      if (!parentId) {
        post('wdg_cms_exp_tree', {}).done(function (r) {
          if (r && r.success) {
            var $t = $('#wdg-exp-tree').empty();
            var $ul = $('<ul>').appendTo($t);
            r.data.forEach(function (n) { $ul.append(nodeLi(n)); });
          }
          if (cb) cb();
        });
        return;
      }
      var $li = findLi(parentId);
      if (!$li.length) {
        loadTree();
        if (cb) cb();
        return;
      }
      post('wdg_cms_exp_node', { id: parentId }).done(function (r) {
        if (!r || !r.success) {
          if (cb) cb();
          return;
        }
        var d = r.data;
        var $node = $li.find('>.wdg-cms-node');
        var tog = d.children.length ? '▼' : '';
        var badge = d.badge ? '<span class="wdg-cms-badge">' + esc(d.badge) + '</span> ' : '';
        $node.attr('class', 'wdg-cms-node' + (d.is_leaf ? ' is-leaf' : '') + ($node.hasClass('sel') ? ' sel' : ''));
        $node.html(
          '<span class="wdg-cms-toggle">' + tog + '</span>' +
          badge +
          '<span class="nm">' + esc(d.name) + '</span> ' +
          '<span class="cnt">' + d.counts.rec_pub + '</span>' +
          (d.counts.rec_draft > 0 ? ' / <span class="dr">' + d.counts.rec_draft + '</span>' : '')
        );
        $li.find('>ul').remove();
        if (d.children.length) {
          var $ul = $('<ul>').appendTo($li);
          d.children.forEach(function (c) { $ul.append(nodeLi(c)); });
        }
        if (cb) cb();
      });
    }

    // Server-side jump search
    var jumpTimer = null;
    $('#wdg-exp-jump').on('input', function () {
      clearTimeout(jumpTimer);
      var q = $.trim($(this).val());
      if (!q) {
        $('#wdg-exp-jump-results').prop('hidden', true);
        return;
      }
      jumpTimer = setTimeout(function () {
        post('wdg_cms_exp_search', { q: q, limit: 30 }).done(function (r) {
          if (!r || !r.success) return;
          var $res = $('#wdg-exp-jump-results');
          if (!r.data.length) {
            $res.html('<div class="wdg-cms-jump-item">' + esc(i18n.noMatches) + '</div>').prop('hidden', false);
            return;
          }
          $res.html(
            r.data.map(function (c) {
              return '<button type="button" class="wdg-cms-jump-item" data-id="' + c.id + '">' +
                esc(c.path) + ' <span class="wdg-cms-muted">(#' + c.id + ' · ' + c.pub + ')</span></button>';
            }).join('')
          ).prop('hidden', false);
        });
      }, 220);
    });

    $('#wdg-exp-jump-results').on('click', '.wdg-cms-jump-item', function () {
      var id = $(this).data('id');
      if (!id) return;
      $('#wdg-exp-jump-results').prop('hidden', true);
      $('#wdg-exp-jump').val('');
      KIDSEL = {};
      PRODSEL = {};
      selectInTree(id);
      showDetail(id);
    });

    $('#wdg-exp-tree').on('click', '.wdg-cms-toggle', function (e) {
      e.stopPropagation();
      var $tog = $(this);
      var $li = $tog.closest('li');
      var id = $li.find('>.wdg-cms-node').data('id');
      if ($li.find('>ul').length) {
        var vis = $li.find('>ul').toggle().is(':visible');
        $tog.text(vis ? '▼' : '▶');
        return;
      }
      post('wdg_cms_exp_node', { id: id }).done(function (r) {
        if (!r || !r.success) return;
        var $ul = $('<ul>').appendTo($li);
        r.data.children.forEach(function (c) { $ul.append(nodeLi(c)); });
        $tog.text('▼');
      });
    });

    $('#wdg-exp-tree').on('click', '.nm', function () {
      var $node = $(this).closest('.wdg-cms-node');
      $('.wdg-cms-node').removeClass('sel');
      $node.addClass('sel');
      KIDSEL = {};
      PRODSEL = {};
      showDetail($node.data('id'));
    });

    function updateKidBar() {
      var n = Object.keys(KIDSEL).length;
      $('#wdg-kid-count').text(n);
      $('#wdg-kid-bar').prop('hidden', n === 0);
      $('#wdg-this-bar').toggleClass('is-locked', n > 0);
      $('#wdg-this-lock-note').prop('hidden', n === 0);
    }

    function updateProdBar() {
      var n = Object.keys(PRODSEL).length;
      $('#wdg-prod-count').text(n);
      $('#wdg-prod-bar').prop('hidden', n === 0);
    }

    function showDetail(id) {
      var ticket = ++detailRequest;
      ++productRequest;
      post('wdg_cms_exp_node', { id: id }).done(function (r) {
        if (ticket !== detailRequest) return;
        if (!r || !r.success) {
          showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true);
          return;
        }
        var d = r.data;
        var c = d.counts;
        CUR_ID = d.id;
        CUR_PARENT = d.parent;
        CUR_NODE = d;
        CUR_CHILDREN = {};

        var kidsRows = d.children.map(function (k) {
          CUR_CHILDREN[k.id] = { name: k.name, path: k.path };
          return (
            '<tr>' +
              '<td><input type="checkbox" class="wdg-kid-check" value="' + k.id + '"></td>' +
              '<td class="' + (k.is_leaf ? 'kid-leaf' : '') + '">' + esc(k.name) + '</td>' +
              '<td class="wdg-cms-muted">' + esc(k.path) + '</td>' +
              '<td>' + k.pub + '</td>' +
              '<td style="color:#996800">' + k.draft + '</td>' +
              '<td>' + k.id + '</td>' +
              '<td><button type="button" class="button button-small wdg-kid-open" data-id="' + k.id + '">' + esc(i18n.openBtn) + '</button></td>' +
            '</tr>'
          );
        }).join('') || '<tr><td colspan="7"><em>' + esc(i18n.noSubcats) + '</em></td></tr>';

        var pathStr = d.path.map(esc).join(' › ');
        var headerLink = d.link
          ? '<a href="' + esc(d.link) + '" target="_blank" rel="noopener noreferrer" title="' + esc(i18n.openShop) + '">' + pathStr + ' ↗</a>'
          : pathStr;

        var html =
          '<p class="wdg-cms-path">' + headerLink + '</p>' +
          '<p class="wdg-cms-muted">ID ' + d.id + ' · ' + esc(d.slug) + '</p>' +
          '<div class="wdg-cms-meta">' +
            '<div class="wdg-cms-stat"><b>' + c.direct_pub + '</b><span>' + esc(i18n.directPub) + '</span></div>' +
            '<div class="wdg-cms-stat draft"><b>' + c.direct_draft + '</b><span>' + esc(i18n.directDraft) + '</span></div>' +
            '<div class="wdg-cms-stat"><b>' + c.rec_pub + '</b><span>' + esc(i18n.recPub) + '</span></div>' +
            '<div class="wdg-cms-stat draft"><b>' + c.rec_draft + '</b><span>' + esc(i18n.recDraft) + '</span></div>' +
            '<div class="wdg-cms-stat"><b>' + d.child_count + '</b><span>' + esc(i18n.subcatsRec) + '</span></div>' +
          '</div>' +
          '<h3>' + esc(i18n.subcategories) + ' <small class="wdg-cms-muted">(' + esc(i18n.selectSubcatsHint) + ')</small></h3>' +
          '<div class="wdg-cms-selbar" id="wdg-kid-bar" hidden>' +
            '<strong>' + esc(i18n.selectedSubcats) + ' <span id="wdg-kid-count">0</span></strong>' +
            '<button type="button" class="button wdg-cms-danger" id="wdg-kid-del">' + esc(i18n.deleteBtn) + '</button>' +
            '<button type="button" class="button" id="wdg-kid-merge">' + esc(i18n.mergeBtn) + '</button>' +
            '<button type="button" class="button" id="wdg-kid-move">' + esc(i18n.moveBtn) + '</button>' +
            '<button type="button" class="button" id="wdg-kid-clear">' + esc(i18n.clearSelection) + '</button>' +
          '</div>' +
          '<table class="wdg-cms-kids"><thead><tr>' +
            '<th><input type="checkbox" id="wdg-kid-all"></th>' +
            '<th>' + esc(i18n.colSubcat) + '</th>' +
            '<th>' + esc(i18n.colPath) + '</th>' +
            '<th>' + esc(i18n.colPub) + '</th>' +
            '<th>' + esc(i18n.colDraft) + '</th>' +
            '<th>' + esc(i18n.colId) + '</th><th></th>' +
          '</tr></thead><tbody>' + kidsRows + '</tbody></table>' +
          '<div class="wdg-cms-thisbar" id="wdg-this-bar">' +
            '<div><strong>' + esc(i18n.thisCatHeader) + '</strong> ' + esc(d.name) + ' <span class="wdg-cms-muted">(#' + d.id + ')</span></div>' +
            '<div class="wdg-cms-actions">' +
              '<button type="button" class="button" id="wdg-show-prod" data-id="' + d.id + '">' + esc(i18n.showProducts) + '</button>' +
              '<button type="button" class="button" id="wdg-rename-btn">' + esc(i18n.renameBtn) + '</button>' +
              '<button type="button" class="button" id="wdg-move-btn" data-id="' + d.id + '">' + esc(i18n.moveThisBtn) + '</button>' +
              '<button type="button" class="button" id="wdg-merge-btn" data-id="' + d.id + '">' + esc(i18n.mergeThisBtn) + '</button>' +
              '<button type="button" class="button" id="wdg-create-btn" data-parent="' + d.id + '">' + esc(i18n.createChildBtn) + '</button>' +
              (d.is_default ? '' : '<button type="button" class="button wdg-cms-danger" id="wdg-del-btn" data-id="' + d.id + '">' + esc(i18n.deleteThisBtn) + '</button>') +
            '</div>' +
            '<p class="wdg-cms-lock-note" id="wdg-this-lock-note" hidden>' + esc(i18n.selectionLockNote) + '</p>' +
          '</div>' +
          '<div id="wdg-prod-wrap" hidden></div>';

        $('#wdg-exp-detail').html(html);
        if (d.is_leaf) {
          loadProducts(d.id, 1);
        }
      });
    }

    function statusLabel(st) {
      var map = {
        publish: i18n.statusPublish || st,
        draft: i18n.statusDraft || st,
        pending: i18n.statusPending || st,
        private: i18n.statusPrivate || st
      };
      return map[st] || st;
    }

    function loadProducts(id, page) {
      var ticket = ++productRequest;
      var per = $('#wdg-prod-per').val() || 20;
      PROD_CTX = id;
      post('wdg_cms_exp_products', { id: id, per: per, page: page }).done(function (r) {
        if (ticket !== productRequest) return;
        if (!r || !r.success) return;
        var d = r.data;
        var rows = d.items.map(function (p) {
          return (
            '<tr>' +
              '<td><input type="checkbox" class="wdg-prod-check" value="' + p.id + '"' + (PRODSEL[p.id] ? ' checked' : '') + '></td>' +
              '<td><a href="' + esc(p.edit) + '" target="_blank" rel="noopener noreferrer" class="wdg-prod-hover" data-id="' + p.id + '">' + esc(p.title) + '</a></td>' +
              '<td>' + esc(p.sku || '') + '</td>' +
              '<td><span class="wdg-cms-badge ' + esc(p.status) + '">' + esc(statusLabel(p.status)) + '</span></td>' +
              '<td>' + p.id + '</td>' +
            '</tr>'
          );
        }).join('') || '<tr><td colspan="5"><em>' + esc(i18n.noProducts) + '</em></td></tr>';

        var pager =
          esc(fmt(i18n.pageOf, d.page, d.pages, d.total)) + ' ' +
          '<button type="button" class="button" ' + (d.page <= 1 ? 'disabled' : '') + ' id="wdg-pprev" data-id="' + id + '" data-p="' + (d.page - 1) + '">‹</button> ' +
          '<button type="button" class="button" ' + (d.page >= d.pages ? 'disabled' : '') + ' id="wdg-pnext" data-id="' + id + '" data-p="' + (d.page + 1) + '">›</button>';

        $('#wdg-prod-wrap').prop('hidden', false).html(
          '<h3>' + esc(i18n.productsHeading) + '</h3>' +
          '<div class="wdg-cms-selbar" id="wdg-prod-bar" hidden>' +
            '<strong>' + esc(i18n.selectedProducts) + ' <span id="wdg-prod-count">0</span></strong>' +
            '<button type="button" class="button" id="wdg-prod-move">' + esc(i18n.moveProducts) + '</button>' +
            '<button type="button" class="button" id="wdg-prod-add">' + esc(i18n.addProducts) + '</button>' +
            '<button type="button" class="button wdg-cms-danger" id="wdg-prod-unlink">' + esc(i18n.unlinkProducts) + '</button>' +
            '<button type="button" class="button" id="wdg-prod-clear">' + esc(i18n.clearSelection) + '</button>' +
          '</div>' +
          '<div class="wdg-cms-toolbar">' +
            '<label>' + esc(i18n.perPage) + ' <select id="wdg-prod-per" data-id="' + id + '"><option>20</option><option>50</option><option>100</option></select></label>' +
            '<span>' + pager + '</span>' +
          '</div>' +
          '<table class="wdg-cms-prodtable"><thead><tr>' +
            '<th><input type="checkbox" id="wdg-prod-all"></th>' +
            '<th>' + esc(i18n.colTitle) + '</th><th>' + esc(i18n.colSku) + '</th><th>' + esc(i18n.colStatus) + '</th><th>' + esc(i18n.colId) + '</th>' +
          '</tr></thead><tbody>' + rows + '</tbody></table>'
        );
        $('#wdg-prod-per').val(per);
        updateProdBar();
      });
    }

    // Hover thumbnails
    $('#wdg-exp-detail').on('mouseenter', '.wdg-prod-hover', function () {
      var $a = $(this);
      var pid = $a.data('id');
      thumbTimer = setTimeout(function () {
        function show(url) {
          if (!url) return;
          if (!$thumbBox) $thumbBox = $('<div class="wdg-cms-thumb-hover"></div>').appendTo('body');
          var off = $a.offset();
          $thumbBox.html('<img src="' + esc(url) + '" alt="" />').css({
            top: off.top + $a.outerHeight() + 6,
            left: off.left,
          }).show();
        }
        if (THUMBCACHE[pid] !== undefined) {
          show(THUMBCACHE[pid]);
          return;
        }
        post('wdg_cms_exp_prod_thumb', { id: pid }).done(function (r) {
          THUMBCACHE[pid] = r && r.success && r.data.url ? r.data.url : '';
          show(THUMBCACHE[pid]);
        });
      }, 180);
    }).on('mouseleave', '.wdg-prod-hover', function () {
      clearTimeout(thumbTimer);
      if ($thumbBox) $thumbBox.hide();
    });

    // Selection bindings
    $('#wdg-exp-detail').on('change', '.wdg-kid-check', function () {
      if (this.checked) KIDSEL[this.value] = true; else delete KIDSEL[this.value];
      updateKidBar();
    }).on('change', '#wdg-kid-all', function () {
      var on = this.checked;
      $('.wdg-kid-check').each(function () {
        this.checked = on;
        if (on) KIDSEL[this.value] = true; else delete KIDSEL[this.value];
      });
      updateKidBar();
    }).on('click', '#wdg-kid-clear', function () {
      KIDSEL = {};
      $('.wdg-kid-check, #wdg-kid-all').prop('checked', false);
      updateKidBar();
    }).on('click', '.wdg-kid-open', function () {
      KIDSEL = {};
      PRODSEL = {};
      showDetail($(this).data('id'));
    }).on('click', '#wdg-show-prod', function () {
      loadProducts($(this).data('id'), 1);
    }).on('click', '#wdg-pprev, #wdg-pnext', function () {
      loadProducts($(this).data('id'), $(this).data('p'));
    }).on('change', '#wdg-prod-per', function () {
      loadProducts($(this).data('id'), 1);
    }).on('change', '.wdg-prod-check', function () {
      if (this.checked) PRODSEL[this.value] = true; else delete PRODSEL[this.value];
      updateProdBar();
    }).on('change', '#wdg-prod-all', function () {
      var on = this.checked;
      $('.wdg-prod-check').each(function () {
        this.checked = on;
        if (on) PRODSEL[this.value] = true; else delete PRODSEL[this.value];
      });
      updateProdBar();
    }).on('click', '#wdg-prod-clear', function () {
      PRODSEL = {};
      $('.wdg-prod-check, #wdg-prod-all').prop('checked', false);
      updateProdBar();
    });

    // Create subcategory modal
    $('#wdg-exp-detail').on('click', '#wdg-create-btn', function () {
      var parentId = $(this).data('parent');
      openModal(
        '<h2>' + esc(i18n.createTitle) + '</h2>' +
        '<p><label>' + esc(i18n.nameLabel) + '<br><input type="text" id="wdg-new-name" class="regular-text" style="width:100%" /></label></p>',
        i18n.createChildBtn,
        function () {
          var name = $.trim($('#wdg-new-name').val());
          if (!name) return;
          post('wdg_cms_exp_create', { name: name, parent: parentId }).done(function (r) {
            closeModal();
            if (!r || !r.success) { showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true); return; }
            refreshBranch(parentId, function () { selectInTree(parentId); showDetail(parentId); });
          });
        }
      );
      $('#wdg-new-name').trigger('focus');
    });

    // Rename / edit slug modal
    $('#wdg-exp-detail').on('click', '#wdg-rename-btn', function () {
      if (!CUR_NODE) return;
      openModal(
        '<h2>' + esc(i18n.renameTitle) + '</h2>' +
        '<p><label>' + esc(i18n.nameLabel) + '<br><input type="text" id="wdg-rn-name" class="regular-text" style="width:100%" value="' + esc(CUR_NODE.name) + '" /></label></p>' +
        '<p><label>' + esc(i18n.slugLabel) + '<br><input type="text" id="wdg-rn-slug" class="regular-text" style="width:100%" value="' + esc(CUR_NODE.slug) + '" /></label></p>',
        i18n.saveChanges,
        function () {
          post('wdg_cms_exp_rename', {
            id: CUR_ID,
            name: $.trim($('#wdg-rn-name').val()),
            slug: $.trim($('#wdg-rn-slug').val()),
          }).done(function (r) {
            closeModal();
            if (!r || !r.success) { showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true); return; }
            refreshBranch(CUR_PARENT, function () { selectInTree(CUR_ID); showDetail(CUR_ID); });
          });
        }
      );
    });

    // Delete single or multiple
    $('#wdg-exp-detail').on('click', '#wdg-del-btn', function () { startDelete([$(this).data('id')]); });
    $('#wdg-exp-detail').on('click', '#wdg-kid-del', function () { startDelete(Object.keys(KIDSEL)); });

    function startDelete(ids) {
      post('wdg_cms_exp_delete', { ids: ids, confirm: 0 }).done(function (r) {
        if (!r || !r.success) { showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true); return; }
        var p = r.data;
        var list = p.rows.map(function (x) {
          return '<div style="padding:4px 0"><strong>' + esc(x.name) + '</strong> (#' + x.id + ')<br><small>' + esc(x.path) + '</small>' +
            (x.subcats ? '<br><em style="color:#8a2424">' + esc(fmt(i18n.deleteSubcatsNote, x.subcats)) + '</em>' : '') + '</div>';
        }).join('');
        openModal(
          '<h2 style="color:#8a2424">' + esc(i18n.deleteConfirmTitle) + '</h2>' +
          '<div class="wdg-cms-danger-box">' + list + '</div>' +
          '<div class="wdg-cms-warn-box"><strong>' + esc(fmt(i18n.deleteSummary, p.categories, p.products_orphaned)) + '</strong></div>' +
          '<p>' + esc(i18n.deleteReassignHint) + '</p>' + pickerMarkup('wdg-del-reassign'),
          i18n.deleteForever,
          function () {
            var reassign = $('#wdg-del-reassign').data('value') || 0;
            $('.wdg-cms-modal-card').html(
              '<h2>' + esc(i18n.deletingProgress) + '</h2>' +
              '<div class="wdg-cms-progwrap"><div class="wdg-cms-progbar" id="wdg-del-bar"></div></div>' +
              '<div id="wdg-del-prog"></div>' +
              '<div class="wdg-cms-modal-footer" id="wdg-prog-footer" hidden>' +
                '<button type="button" class="button" id="wdg-modal-cancel">' + esc(i18n.close || i18n.cancel || 'Close') + '</button>' +
              '</div>'
            );
            var first = 1;
            var totalDeleted = 0;
            var startTotal = 0;
            (function step() {
              post('wdg_cms_exp_delete', { ids: ids, confirm: 1, token: p.token, first: first, reassign: reassign, batch: 15 }).done(function (r2) {
                if (!r2 || !r2.success) {
                  $('#wdg-del-prog').text((r2 && r2.data && r2.data.msg) || i18n.errorGeneric);
                  $('#wdg-prog-footer').prop('hidden', false);
                  return;
                }
                first = 0;
                totalDeleted += r2.data.deleted;
                if (startTotal === 0) startTotal = r2.data.remaining + r2.data.deleted;
                var pct = startTotal > 0 ? Math.round((100 * (startTotal - r2.data.remaining)) / startTotal) : 100;
                $('#wdg-del-bar').css('width', pct + '%');
                $('#wdg-del-prog').text(fmt(i18n.deletedStats, totalDeleted, r2.data.remaining));
                if (!r2.data.done && (r2.data.stopped || (!r2.data.progress && r2.data.deleted === 0))) {
                  var errs = (r2.data.errors || []).join(' | ');
                  $('#wdg-del-prog').text(fmt(i18n.deleteStopped, r2.data.remaining) + (errs ? ' ' + errs : ''));
                  $('#wdg-prog-footer').prop('hidden', false);
                  return;
                }
                if (!r2.data.done) { setTimeout(step, 50); return; }
                closeModal();
                KIDSEL = {};
                var deletedOpen = ids.map(String).indexOf(String(CUR_ID)) > -1;
                var landOn = deletedOpen ? CUR_PARENT : CUR_ID;
                refreshBranch(landOn, function () {
                  selectInTree(landOn);
                  if (landOn) showDetail(landOn); else $('#wdg-exp-detail').empty();
                });
              });
            })();
          },
          true
        );
        wireAjaxPicker('wdg-del-reassign', 0, ids);
      });
    }

    // Merge single or multiple (chunked!)
    $('#wdg-exp-detail').on('click', '#wdg-merge-btn', function () { startMerge([$(this).data('id')]); });
    $('#wdg-exp-detail').on('click', '#wdg-kid-merge', function () { startMerge(Object.keys(KIDSEL)); });

    function startMerge(ids) {
      var opts = ids.map(function (i) {
        var info = CUR_CHILDREN[i] || (String(i) === String(CUR_ID) && CUR_NODE ? { name: CUR_NODE.name, path: CUR_NODE.path.join(' › ') } : { name: '#' + i, path: '' });
        return '<option value="' + i + '">' + esc(info.name + ' (#' + i + ')' + (info.path ? ' — ' + info.path : '')) + '</option>';
      }).join('');
      openModal(
        '<h2>' + esc(i18n.mergeChooseTitle) + '</h2>' +
        '<p>' + esc(i18n.mergeChooseDesc) + '</p>' +
        '<select id="wdg-merge-surv" style="width:100%">' + opts + '<option value="">' + esc(i18n.searchOtherCat) + '</option></select>' +
        '<div id="wdg-merge-pick-wrap" hidden style="margin-top:10px">' + pickerMarkup('wdg-merge-other') + '</div>',
        i18n.continueBtn,
        function () {
          var target = $('#wdg-merge-surv').val();
          if (target === '') target = $('#wdg-merge-other').data('value') || '';
          if (!target) { showToast(i18n.selectTargetErr, true); return; }
          var sources = ids.filter(function (x) { return String(x) !== String(target); });
          if (!sources.length) { showToast(i18n.selectTargetErr, true); return; }
          closeModal();
          post('wdg_cms_exp_merge', { sources: sources, target: target, confirm: 0 }).done(function (r) {
            if (!r || !r.success) { showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true); return; }
            var p = r.data;
            var list = p.rows.map(function (x) {
              return '<li><strong>' + esc(x.name) + '</strong> (#' + x.id + ') — ' + x.move + '</li>';
            }).join('');
            openModal(
              '<h2>' + esc(i18n.mergeConfirmTitle) + '</h2>' +
              '<p><strong>' + esc(i18n.mergeTargetLabel) + '</strong> ' + esc(p.target_name) + '<br><small>' + esc(p.target_path) + '</small></p>' +
              '<ul>' + list + '</ul>' +
              '<div class="wdg-cms-warn-box">' + esc(fmt(i18n.mergeWarn, p.move_total)) + '</div>',
              i18n.mergeBtn,
              function () {
                $('.wdg-cms-modal-card').html(
                  '<h2>' + esc(i18n.mergingProgress) + '</h2>' +
                  '<div id="wdg-merge-prog"></div>' +
                  '<div class="wdg-cms-modal-footer" id="wdg-prog-footer" hidden>' +
                    '<button type="button" class="button" id="wdg-modal-cancel">' + esc(i18n.close || i18n.cancel || 'Close') + '</button>' +
                  '</div>'
                );
                (function step() {
                  post('wdg_cms_exp_merge', { sources: sources, target: target, confirm: 1 }).done(function (r2) {
                    if (!r2 || !r2.success) {
                      var errMsg = (r2 && r2.data && r2.data.msg) || i18n.errorGeneric;
                      showToast(errMsg, true);
                      $('#wdg-merge-prog').text(errMsg);
                      $('#wdg-prog-footer').prop('hidden', false);
                      return;
                    }
                    if ((r2.data.errors || []).length) {
                      $('#wdg-merge-prog').text(r2.data.errors.join(' | '));
                      $('#wdg-prog-footer').prop('hidden', false);
                      return;
                    }
                    if (!r2.data.done && !r2.data.moved && !r2.data.deleted) {
                      $('#wdg-merge-prog').text(i18n.errorGeneric);
                      $('#wdg-prog-footer').prop('hidden', false);
                      return;
                    }
                    if (!r2.data.done) { setTimeout(step, 50); return; }
                    closeModal();
                    KIDSEL = {};
                    var mergedOpen = sources.map(String).indexOf(String(CUR_ID)) > -1;
                    var branchToRefresh = mergedOpen ? CUR_PARENT : CUR_ID;
                    refreshBranch(branchToRefresh, function () { selectInTree(target); showDetail(target); });
                  });
                })();
              }
            );
          });
        }
      );
      $('#wdg-merge-surv').on('change', function () {
        var other = $(this).val() === '';
        $('#wdg-merge-pick-wrap').prop('hidden', !other);
        if (other) wireAjaxPicker('wdg-merge-other', 0, []);
      });
    }

    // Move single or multiple
    $('#wdg-exp-detail').on('click', '#wdg-move-btn', function () { startMove([$(this).data('id')]); });
    $('#wdg-exp-detail').on('click', '#wdg-kid-move', function () { startMove(Object.keys(KIDSEL)); });

    function startMove(ids) {
      var title = ids.length === 1 ? i18n.moveTitle : fmt(i18n.moveManyTitle, ids.length);
      openModal(
        '<h2>' + esc(title) + '</h2>' +
        pickerMarkup('wdg-move-target') +
        '<p><label><input type="checkbox" id="wdg-move-top"> ' + esc(i18n.moveTopLevel) + '</label></p>',
        i18n.moveBtn,
        function () {
          var top = $('#wdg-move-top').is(':checked');
          var np = top ? 0 : ($('#wdg-move-target').data('value') || '');
          if (np === '' && !top) { showToast(i18n.selectTargetErr, true); return; }
          var oldParent = ids.length === 1 && String(ids[0]) === String(CUR_ID) ? CUR_PARENT : CUR_ID;
          (function next(k) {
            if (k >= ids.length) {
              closeModal();
              KIDSEL = {};
              refreshBranch(oldParent, function () {
                var land = ids.length === 1 ? ids[0] : CUR_ID;
                refreshBranch(np, function () { selectInTree(land); showDetail(land); });
              });
              return;
            }
            post('wdg_cms_exp_move', { id: ids[k], parent: np }).done(function (r) {
              if (!r || !r.success) showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true);
              next(k + 1);
            });
          })(0);
        }
      );
      wireAjaxPicker('wdg-move-target', ids.length === 1 ? ids[0] : 0, ids);
    }

    // Product bulk unlink / move / add
    $('#wdg-exp-detail').on('click', '#wdg-prod-unlink', function () {
      var ids = Object.keys(PRODSEL);
      if (!ids.length) return;
      openModal(
        '<h2>' + esc(i18n.unlinkTitle) + '</h2><div class="wdg-cms-warn-box">' + esc(fmt(i18n.unlinkDesc, ids.length)) + '</div>',
        i18n.unlinkProducts,
        function () {
          post('wdg_cms_exp_prod_unlink', { from: PROD_CTX, products: ids }).done(function (r) {
            closeModal();
            if (!r || !r.success) { showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true); return; }
            PRODSEL = {};
            var msg = fmt(i18n.unlinkedResult, r.data.unlinked) + (r.data.orphaned ? ' ' + fmt(i18n.orphanedSuffix, r.data.orphaned) : '');
            showToast(msg, false);
            showDetail(PROD_CTX);
          });
        },
        true
      );
    });

    $('#wdg-exp-detail').on('click', '#wdg-prod-move', function () { moveProducts('replace'); });
    $('#wdg-exp-detail').on('click', '#wdg-prod-add', function () { moveProducts('add'); });

    function moveProducts(mode) {
      var ids = Object.keys(PRODSEL);
      if (!ids.length) return;
      var title = mode === 'replace' ? i18n.moveProducts : i18n.addProducts;
      openModal('<h2>' + esc(title) + '</h2>' + pickerMarkup('wdg-prod-to'), i18n.apply, function () {
        var target = $('#wdg-prod-to').data('value') || '';
        if (!target) { showToast(i18n.selectTargetErr, true); return; }
        post('wdg_cms_exp_prod_move', { from: PROD_CTX, target: target, mode: mode, products: ids }).done(function (r) {
          closeModal();
          if (!r || !r.success) { showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true); return; }
          PRODSEL = {};
          showToast((r.data.errors || []).length ? r.data.errors.join(' | ') : fmt(i18n.movedProductsOk, r.data.moved), (r.data.errors || []).length > 0);
          showDetail(PROD_CTX);
        });
      });
      wireAjaxPicker('wdg-prod-to', 0, []);
    }

    $('#wdg-exp-recount').on('click', function () {
      var $b = $(this).prop('disabled', true);
      showToast(i18n.recounting, false);
      post('wdg_cms_exp_recount', {}).done(function (r) {
        showToast((r && r.data && r.data.msg) || i18n.errorGeneric, !(r && r.success));
        loadTree();
        if (CUR_ID) showDetail(CUR_ID);
      }).always(function () {
        $b.prop('disabled', false);
      });
    });

    loadTree();
  }

  // =========================================================================
  // TAB 2: THUMBNAIL AUDIT & BULK SWAP
  // =========================================================================
  if (cfg.tab === 'thumbnails' && $('#wdg-th-grid').length) {
    var TH_PAGE = 1;
    var LAST_TH_SEARCH = null;
    var thumbUsersRequest = 0;

    function loadThumbGrid(page) {
      TH_PAGE = page || 1;
      var per = $('#wdg-th-per').val() || 24;
      $('#wdg-th-grid').text(i18n.loading);
      post('wdg_cms_th_list', { per: per, page: TH_PAGE }).done(function (r) {
        if (!r || !r.success) return;
        var d = r.data;
        var $g = $('#wdg-th-grid').empty();
        if (!d.items.length) {
          $g.text(i18n.noThumbsFound);
        }
        d.items.forEach(function (it) {
          var imgHtml = it.url ? '<img src="' + esc(it.url) + '" alt="" />' : '<div style="height:105px;line-height:105px;background:#fcf0f1;color:#8a2424">' + esc(i18n.brokenImg) + '</div>';
          $g.append(
            '<div class="wdg-cms-thumb-card" data-id="' + it.attach_id + '">' +
              imgHtml +
              '<div class="cnt">' + it.count + '×</div>' +
              '<div class="fn">' + esc(it.filename || ('#' + it.attach_id)) + '</div>' +
            '</div>'
          );
        });
        $('#wdg-th-pager').html(
          esc(fmt(i18n.pageOf, d.page, d.pages, d.total)) + ' ' +
          '<button type="button" class="button" ' + (d.page <= 1 ? 'disabled' : '') + ' id="wdg-th-prev">‹</button> ' +
          '<button type="button" class="button" ' + (d.page >= d.pages ? 'disabled' : '') + ' id="wdg-th-next">›</button>'
        );
      });
    }

    function applyThumbAction(terms, removeMode) {
      if (!terms.length) return;
      function confirmSwap(attachId) {
        post('wdg_cms_th_swap', { new: attachId || 0, remove: removeMode ? 1 : 0, terms: terms, confirm: 0 }).done(function (r) {
          if (!r || !r.success) { showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true); return; }
          var p = r.data;
          var title = removeMode ? i18n.confirmThumbRemove : i18n.confirmThumbSwap;
          var warn = fmt(removeMode ? i18n.thumbRemoveWarn : i18n.thumbSwapWarn, p.count);
          var imgPreview = !removeMode && p.new_url ? '<p><img src="' + esc(p.new_url) + '" alt="" style="width:90px;height:90px;object-fit:cover;border-radius:4px" /></p>' : '';
          openModal('<h2>' + esc(title) + '</h2>' + imgPreview + '<div class="wdg-cms-warn-box">' + esc(warn) + '</div>', i18n.apply, function () {
            post('wdg_cms_th_swap', { new: attachId || 0, remove: removeMode ? 1 : 0, terms: terms, confirm: 1, token: p.token }).done(function (r2) {
              closeModal();
              if (!r2 || !r2.success) { showToast((r2 && r2.data && r2.data.msg) || i18n.errorGeneric, true); return; }
              showToast(fmt(i18n.thumbsUpdated, r2.data.changed), false);
              loadThumbGrid(TH_PAGE);
              $('#wdg-th-detail').prop('hidden', true);
              if (LAST_TH_SEARCH && !$('#wdg-th-searchres').prop('hidden')) {
                runThumbSearch(LAST_TH_SEARCH);
              }
            });
          }, removeMode);
        });
      }

      if (removeMode) {
        confirmSwap(0);
        return;
      }
      var frame = wp.media({ title: i18n.chooseImage, multiple: false, library: { type: 'image' } });
      frame.on('select', function () {
        var att = frame.state().get('selection').first().toJSON();
        confirmSwap(att.id);
      });
      frame.open();
    }

    var thumbSearchRequest = 0;
    function runThumbSearch(mode) {
      var ticket = ++thumbSearchRequest;
      var q = $.trim($('#wdg-th-search').val());
      if (mode !== 'missing' && !q) {
        LAST_TH_SEARCH = null;
        $('#wdg-th-searchres').prop('hidden', true);
        return;
      }
      LAST_TH_SEARCH = mode;
      $('#wdg-th-searchinfo').text(i18n.loading);
      post('wdg_cms_th_search', { mode: mode, q: q }).done(function (r) {
        if (ticket !== thumbSearchRequest) return;
        if (!r || !r.success) { $('#wdg-th-searchinfo').text((r && r.data && r.data.msg) || i18n.errorGeneric); return; }
        var list = r.data.terms || [];
        $('#wdg-th-searchinfo').text(r.data.truncated ? i18n.searchLimit : fmt(i18n.matchesFound, list.length));
        if (!list.length) {
          $('#wdg-th-searchres').prop('hidden', false).html('<p><em>' + esc(i18n.noMatches) + '</em></p>');
          return;
        }
        var rows = list.map(function (c) {
          var img = c.img ? '<img src="' + esc(c.img) + '" alt="" />' : (c.broken ? '<span style="color:#8a2424">' + esc(i18n.brokenImg) + '</span>' : '—');
          return '<tr><td><input type="checkbox" class="wdg-sr-term" value="' + c.id + '" checked></td><td>' + img + '</td><td><strong>' + esc(c.name) + '</strong></td><td class="wdg-cms-muted">' + esc(c.path) + '</td><td>#' + c.id + '</td></tr>';
        }).join('');
        $('#wdg-th-searchres').prop('hidden', false).html(
          '<div class="wdg-cms-toolbar">' +
            '<div>' +
              '<button type="button" class="button button-primary" id="wdg-sr-apply">' + esc(i18n.applyImageSelected) + '</button> ' +
              '<button type="button" class="button wdg-cms-danger" id="wdg-sr-remove">' + esc(i18n.removeSelected) + '</button> ' +
              '<label style="margin-left:8px"><input type="checkbox" id="wdg-sr-all" checked> ' + esc(i18n.selectAll) + '</label>' +
            '</div>' +
            '<span class="wdg-cms-muted" id="wdg-sr-cnt">' + esc(fmt(i18n.selectedCount, list.length)) + '</span>' +
          '</div>' +
          '<table><thead><tr><th></th><th></th><th>' + esc(i18n.colSubcat) + '</th><th>' + esc(i18n.colPath) + '</th><th>' + esc(i18n.colId) + '</th></tr></thead><tbody>' + rows + '</tbody></table>'
        );
      }).fail(function () { if (ticket === thumbSearchRequest) $('#wdg-th-searchinfo').text(i18n.errorGeneric); });
    }

    $('#wdg-th-per').on('change', function () { loadThumbGrid(1); });
    $('#wdg-th-pager').on('click', '#wdg-th-prev', function () { loadThumbGrid(TH_PAGE - 1); })
      .on('click', '#wdg-th-next', function () { loadThumbGrid(TH_PAGE + 1); });

    $('#wdg-th-grid').on('click', '.wdg-cms-thumb-card', function () {
      var ticket = ++thumbUsersRequest;
      $('.wdg-cms-thumb-card').removeClass('active');
      $(this).addClass('active');
      var aid = $(this).data('id');
      post('wdg_cms_th_users', { attach_id: aid }).done(function (r) {
        if (ticket !== thumbUsersRequest) return;
        if (!r || !r.success) return;
        var rows = r.data.terms.map(function (t) {
          return '<div class="wdg-cms-thumb-row"><input type="checkbox" class="wdg-th-term" value="' + t.id + '" checked> <span><strong>' + esc(t.name) + '</strong> (#' + t.id + ')<br><small class="wdg-cms-muted">' + esc(t.path) + '</small></span></div>';
        }).join('');
        $('#wdg-th-detail').prop('hidden', false).html(
          '<div class="wdg-cms-thumb-head">' +
            (r.data.url ? '<img src="' + esc(r.data.url) + '" alt="" />' : '') +
            '<div><h3 style="margin:0">' + esc(fmt(i18n.imageIdLabel, aid)) + '</h3>' +
            '<p class="description">' + esc(fmt(i18n.usedByCount, r.data.terms.length)) + '</p>' +
            '<button type="button" class="button button-primary" id="wdg-th-swap-btn">' + esc(i18n.replaceSelected) + '</button> ' +
            '<button type="button" class="button wdg-cms-danger" id="wdg-th-rem-btn">' + esc(i18n.removeSelected) + '</button> ' +
            '<label style="margin-left:8px"><input type="checkbox" id="wdg-th-all" checked> ' + esc(i18n.selectAll) + '</label></div>' +
          '</div><div class="wdg-cms-thumb-list">' + rows + '</div>'
        );
      });
    });

    $('#wdg-th-detail').on('change', '#wdg-th-all', function () { $('.wdg-th-term').prop('checked', this.checked); })
      .on('click', '#wdg-th-swap-btn', function () {
        applyThumbAction($('.wdg-th-term:checked').map(function () { return this.value; }).get(), false);
      }).on('click', '#wdg-th-rem-btn', function () {
        applyThumbAction($('.wdg-th-term:checked').map(function () { return this.value; }).get(), true);
      });

    $('#wdg-th-searchbtn').on('click', function () { runThumbSearch($('#wdg-th-mode').val() || 'all'); });
    $('#wdg-th-missingbtn').on('click', function () { runThumbSearch('missing'); });
    $('#wdg-th-search').on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); runThumbSearch($('#wdg-th-mode').val() || 'all'); } });

    $('#wdg-th-searchres').on('change', '#wdg-sr-all', function () {
      $('.wdg-sr-term').prop('checked', this.checked);
      $('#wdg-sr-cnt').text(fmt(i18n.selectedCount, $('.wdg-sr-term:checked').length));
    }).on('change', '.wdg-sr-term', function () {
      $('#wdg-sr-cnt').text(fmt(i18n.selectedCount, $('.wdg-sr-term:checked').length));
    }).on('click', '#wdg-sr-apply', function () {
      applyThumbAction($('.wdg-sr-term:checked').map(function () { return this.value; }).get(), false);
    }).on('click', '#wdg-sr-remove', function () {
      applyThumbAction($('.wdg-sr-term:checked').map(function () { return this.value; }).get(), true);
    });

    loadThumbGrid(1);
  }

  // =========================================================================
  // TAB 3: RESUMABLE BATCH MAINTENANCE WITH SCOPE ROOT & DRY-RUN PREVIEW
  // =========================================================================
  if (cfg.tab === 'maintenance' && $('#wdg-mt-tasks').length) {
    var LOOP = {};
    var SCOPE_ROOT = 0;
    var scopeTimer = null;

    $('#wdg-mt-scope-input').on('input focus', function () {
      clearTimeout(scopeTimer);
      var q = $.trim($(this).val());
      scopeTimer = setTimeout(function () {
        post('wdg_cms_exp_search', { q: q, limit: 30 }).done(function (r) {
          if (!r || !r.success) return;
          var $drop = $('#wdg-mt-scope-drop');
          if (!r.data.length) {
            $drop.html('<div class="wdg-cms-jump-item">' + esc(i18n.noMatches) + '</div>').prop('hidden', false);
            return;
          }
          $drop.html(
            r.data.map(function (c) {
              return '<button type="button" class="wdg-cms-jump-item" data-id="' + c.id + '">' + esc(c.path) + ' (#' + c.id + ')</button>';
            }).join('')
          ).prop('hidden', false);
        });
      }, 200);
    });

    $('#wdg-mt-scope-drop').on('mousedown', '.wdg-cms-jump-item', function (e) {
      e.preventDefault();
      var cid = $(this).data('id');
      if (!cid) return;
      SCOPE_ROOT = Number(cid);
      clearPermalinkReviews();
      $('#wdg-mt-scope-badge').text($(this).text()).attr('data-root', SCOPE_ROOT);
      $('#wdg-mt-scope-clear').prop('hidden', false);
      $('#wdg-mt-scope-input').val('');
      $('#wdg-mt-scope-drop').prop('hidden', true);
    });

    $('#wdg-mt-scope-clear').on('click', function () {
      SCOPE_ROOT = 0;
      clearPermalinkReviews();
      $('#wdg-mt-scope-badge').text(i18n.allCategoriesScope).attr('data-root', 0);
      $(this).prop('hidden', true);
    });

    $(document).on('click', function (e) {
      if (!$(e.target).closest('.wdg-cms-scope-bar').length) {
        $('#wdg-mt-scope-drop').prop('hidden', true);
      }
    });


    function permalinkTask(task) { return task === 'permalinks' || task === 'product_permalinks'; }
    function clearPermalinkReviews() {
      $('.wdg-mt-card').each(function () {
        var $card = $(this);
        if (!permalinkTask($card.data('task'))) return;
        $card.removeData('permalink-review').data('preview-request', {});
        $card.find('.mt-start').prop('disabled', true).text(i18n.permalinkApplyLabel);
        $card.find('.wdg-mt-preview').empty().prop('hidden', true);
      });
    }
    function renderPermalinkPreview($box, d) {
      var html = '<p>' + esc(d.policy || '') + '</p><strong>' + esc(fmt(i18n.permalinkPreviewResult, d.affected, d.scope_total)) + '</strong>';
      if (d.remaining_candidates) html += '<p>' + esc(fmt(i18n.permalinkRemaining, d.remaining_candidates)) + '</p>';
      if (d.skipped_nonpublic) html += '<p>' + esc(fmt(i18n.permalinkSkipped, d.skipped_nonpublic)) + '</p>';
      html += '<ul>' + (d.rows || []).map(function (row) {
        return '<li><strong>' + esc(row.name) + ' (#' + esc(row.id) + ')</strong>: ' + esc(row.before_slug) + ' → ' + esc(row.after_slug) +
          '<br>' + esc(i18n.permalinkOldUrl) + ' ' + esc(row.before_url) + '<br>' + esc(i18n.permalinkNewUrl) + ' ' + esc(row.after_url) +
          (row.descendant_count ? '<br>' + esc(fmt(i18n.permalinkDescendants, row.descendant_count)) : '') + '</li>';
      }).join('') + '</ul>';
      if (d.diagnostic_count) html += '<p>' + esc(fmt(i18n.permalinkDiagnostics, d.diagnostic_count)) + '</p><ul>' + (d.diagnostics || []).map(function (row) { return '<li>#' + esc(row.id) + ': ' + esc(row.message) + '</li>'; }).join('') + '</ul>';
      $box.html(html);
    }

    function renderTaskCard(card, ps, lastrun) {
      var $c = $(card);
      if (permalinkTask($c.data('task'))) {
        var review = $c.data('permalink-review');
        $c.find('.mt-start').text(i18n.permalinkApplyLabel).prop('disabled', !review || review.scope !== SCOPE_ROOT);
      }
      $c.data('job', ps ? ps.job : '');
      $c.find('.lr').text(lastrun || '—');
      if (!ps) {
        $c.find('.wdg-mt-stat').text('—');
        $c.find('.wdg-cms-progbar').css('width', '0%');
        $c.find('.mt-start').prop('hidden', false);
        $c.find('.mt-resume, .mt-pause, .mt-reset').prop('hidden', true);
        return;
      }
      var pct = ps.total > 0 ? Math.round((100 * ps.processed) / ps.total) : (ps.status === 'done' ? 100 : 0);
      $c.find('.wdg-cms-progbar').css('width', pct + '%');
      var running = !!LOOP[ps.task];
      var active = ps.status === 'running';
      var statText =
        (ps.status === 'done' ? i18n.maintDone + ' ' : '') +
        fmt(i18n.maintStatLine, ps.processed, ps.total, ps.changed) +
        (active && !running ? ' ' + i18n.maintPaused : '');
      $c.find('.wdg-mt-stat').text(statText + ((ps.errors || []).length ? ' ' + ps.errors.join(' | ') : ''));
      $c.find('.mt-start').prop('hidden', active);
      $c.find('.mt-resume').prop('hidden', !(active && !running));
      $c.find('.mt-pause').prop('hidden', !(active && running));
      $c.find('.mt-reset').prop('hidden', false);
    }

    function loadMaintStatus(cb) {
      post('wdg_cms_mt_status', {}).done(function (r) {
        if (!r || !r.success) return;
        $('.wdg-mt-card').each(function () {
          var task = $(this).data('task');
          var info = r.data[task] || {};
          renderTaskCard(this, info.state, info.lastrun);
        });
        if (cb) cb();
      });
    }

    function runMaintLoop(task, card) {
      var job = $(card).data('job') || '';
      var run = {};
      LOOP[task] = run;
      $(card).find('.mt-pause').prop('hidden', false);
      $(card).find('.mt-resume, .mt-start').prop('hidden', true);
      (function step() {
        if (LOOP[task] !== run) return;
        post('wdg_cms_mt_step', { task: task, job: job }).done(function (r) {
          if (LOOP[task] !== run) return;
          if (!r || !r.success) {
            var errMsg = (r && r.data && r.data.msg) || i18n.errorGeneric;
            LOOP[task] = false;
            showToast(errMsg, true);
            $(card).find('.wdg-mt-stat').text(errMsg);
            loadMaintStatus(function () {
              $(card).find('.wdg-mt-stat').text(errMsg);
            });
            return;
          }
          renderTaskCard(card, r.data, $(card).find('.lr').text());
          if (r.data.status !== 'running') {
            LOOP[task] = false;
            loadMaintStatus();
            return;
          }
          setTimeout(step, 50);
        }).fail(function (xhr) {
          if (LOOP[task] !== run) return;
          $(card).find('.wdg-mt-stat').text(fmt(i18n.maintServerErr, xhr.status));
          LOOP[task] = false;
          $(card).find('.mt-resume').prop('hidden', false);
          $(card).find('.mt-pause').prop('hidden', true);
        });
      })();
    }

    $('#wdg-mt-tasks').on('click', '.mt-preview', function () {
      var $card = $(this).closest('.wdg-mt-card');
      var task = $card.data('task'), scope = SCOPE_ROOT, request = {};
      $card.data('preview-request', request).removeData('permalink-review');
      if (permalinkTask(task)) $card.find('.mt-start').prop('disabled', true);
      var $box = $card.find('.wdg-mt-preview').prop('hidden', false).text(i18n.loading);
      post('wdg_cms_mt_preview', { task: task, scope_root: scope }).done(function (r) {
        if ($card.data('preview-request') !== request || SCOPE_ROOT !== scope) return;
        if (!r || !r.success) { $box.text((r && r.data && r.data.msg) || i18n.errorGeneric); return; }
        var d = r.data;
        if (permalinkTask(task)) {
          renderPermalinkPreview($box, d);
          if (d.token && d.affected) $card.data('permalink-review', { token: d.token, scope: scope });
          $card.find('.mt-start').prop('disabled', !d.token || !d.affected);
          return;
        }
        if (!d.affected) { $box.text(i18n.previewNone); return; }
        var header = '<strong>' + esc(fmt(i18n.previewResult, d.affected, d.scope_total)) + '</strong>';
        var samples = (d.samples || []).map(function (s) { return '<li>' + esc(s) + '</li>'; }).join('');
        $box.html(header + (samples ? '<ul style="margin:6px 0 0 18px">' + samples + '</ul>' : ''));
      }).fail(function () { if ($card.data('preview-request') === request && SCOPE_ROOT === scope) $box.text(i18n.errorGeneric); });
    }).on('click', '.mt-start', function () {
      var $card = $(this).closest('.wdg-mt-card');
      var task = $card.data('task');
      var payload = { task: task, scope_root: SCOPE_ROOT, job: $card.data('job') || '' };
      if (permalinkTask(task)) {
        var review = $card.data('permalink-review');
        if (!review || review.scope !== SCOPE_ROOT) { showToast(i18n.permalinkPreviewFirst, true); return; }
        if (!window.confirm(i18n.permalinkConfirm)) return;
        payload.review_token = review.token;
        payload.confirm = 1;
      } else if (!window.confirm(fmt(i18n.maintStartConfirm, $card.find('h2').text()))) return;
      $(this).prop('disabled', true);
      post('wdg_cms_mt_start', payload).done(function (r) {
        if (!r || !r.success) { showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true); return; }
        $card.removeData('permalink-review').data('preview-request', {});
        renderTaskCard($card[0], r.data, $card.find('.lr').text());
        runMaintLoop(task, $card[0]);
      }).fail(function () {
        showToast(i18n.errorGeneric, true);
      }).always(function () {
        if (!permalinkTask(task)) {
          $card.find('.mt-start').prop('disabled', false);
        } else {
          var rev = $card.data('permalink-review');
          if (rev && rev.scope === SCOPE_ROOT) {
            $card.find('.mt-start').prop('disabled', false);
          }
        }
      });
    }).on('click', '.mt-resume', function () {
      var $card = $(this).closest('.wdg-mt-card');
      runMaintLoop($card.data('task'), $card[0]);
    }).on('click', '.mt-pause', function () {
      var $card = $(this).closest('.wdg-mt-card');
      LOOP[$card.data('task')] = false;
      $(this).prop('hidden', true);
      $card.find('.mt-resume').prop('hidden', false);
    }).on('click', '.mt-reset', function () {
      var $card = $(this).closest('.wdg-mt-card');
      var task = $card.data('task');
      if (!window.confirm(i18n.maintResetConfirm)) return;
      LOOP[task] = false;
      $card.removeData('permalink-review').data('preview-request', {});
      post('wdg_cms_mt_reset', { task: task, job: $card.data('job') || '' }).done(function (r) {
        if (!r || !r.success) { showToast((r && r.data && r.data.msg) || i18n.errorGeneric, true); loadMaintStatus(); return; }
        renderTaskCard($card[0], null, $card.find('.lr').text());
        $card.find('.wdg-mt-stat').text(i18n.maintResetOk);
      });
    });

    loadMaintStatus();
  }
});
