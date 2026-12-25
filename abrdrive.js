/* AbrDrive for Roundcube: the Attach from AbrDrive and Save to AbrDrive dialogs. */
(function () {
  const t = (key) => rcmail.gettext(key, 'abrdrive');
  const el = (tag, attrs, text) => $(`<${tag}>`).attr(attrs || {}).text(text || '');
  const link = (text, click) =>
    el('a', { href: '#', role: 'button' }, text).on('click', (e) => {
      e.preventDefault();
      click();
    });
  const field = (label, input) => {
    // the skin styles only what is in a dialog when it opens
    input.attr('id', `abrdrive-${input.attr('name')}`).addClass(input.is('select') ? 'form-control custom-select' : 'form-control');
    return el('div', { class: 'form-group' }).append(el('label', { for: input.attr('id') }, label), input);
  };
  // display_message takes HTML
  const say = (text, type) => rcmail.display_message(rcmail.quote_html(text), type);

  // Runs a plugin action. Rejects with { error }, or with nothing when Roundcube has shown its own message.
  function call(action, data, busyText) {
    const lock = busyText && rcmail.set_busy(true, busyText);
    return new Promise((resolve, reject) => {
      rcmail.http_post(`plugin.abrdrive.${action}`, data || {}, lock).then(
        (response) => {
          const found = (response.callbacks || []).find((c) => c[0] === 'plugin.abrdrive');
          if (!found || found[1].error) reject(found && found[1]);
          else resolve(found[1]);
        },
        () => reject()
      );
    });
  }

  // yyyy-mm-dd of the day `days` after today, local time
  function dayAfter(days) {
    const now = new Date();
    const at = new Date(now.getFullYear(), now.getMonth(), now.getDate() + days);
    return [at.getFullYear(), at.getMonth() + 1, at.getDate()].map((n) => String(n).padStart(2, '0')).join('-');
  }

  // Puts the server's link at the cursor; false when it did not arrive in the body.
  function insertLink(url) {
    const html = rcmail.quote_html(url.replace(/&/g, '&amp;')); // quote_html leaves & as it is
    try {
      rcmail.editor.replace({ html: `<a href="${html}">${html}</a>&nbsp;`, text: `${url} ` }); // the space keeps the next text or link out of this one
      const rich = rcmail.editor.editor;
      const body = rich ? rich.getContent() : $(`#${rcmail.editor.id}`).val();
      return body.includes(new URL(url).pathname);
    } catch (e) {
      return false; // the share exists: the user must hear where to find it
    }
  }

  // One dialog for both: `part` is the attachment to save, or null to share while writing a mail.
  function openDialog(part) {
    const compose = part === null;
    let folders = []; // the open folder's rows from My Drive down
    let page = 0;
    let turn = 0;
    let picked = null;
    let ready = false;
    let busy = false;
    let terms = false;
    let closed = false;

    const body = el('div', { class: 'formcontent' });
    const list = el('ul', { class: 'listing' }).css({ maxHeight: '15em', overflow: 'auto' });
    const path = el('p');
    const more = link(t(compose ? 'loadMoreItems' : 'loadMore'), () => show(folders, page + 1));

    const audience = el('select', { name: 'audience' }).append(
      el('option', { value: 'people' }, t('audiencePeople')),
      el('option', { value: 'anyone' }, t('audienceAnyone'))
    );
    const audienceNote = el('p', { class: 'hint' });
    const expiry = el('input', { name: 'expiry', type: 'date', min: dayAfter(1) }).val(dayAfter(30));
    const password = el('input', { name: 'password', type: 'password', autocomplete: 'new-password' });
    const passwordNote = el('p', { class: 'hint' });
    const folderNote = el('p', { class: 'hint' }, t('openFolder'));
    const accept = el('input', { type: 'checkbox', id: 'abrdrive-accept' });
    const acceptText = el('label', { for: 'abrdrive-accept' });
    const acceptRow = el('p').append(accept, ' ', acceptText);

    const popup = rcmail.show_popup_dialog(
      body,
      t(compose ? 'titleAttach' : 'title'),
      [
        { text: t(compose ? 'insert' : 'save'), class: `mainaction ${compose ? 'insert' : 'save'}`, click: () => (compose ? share() : save()) },
        { text: rcmail.gettext('cancel'), class: 'cancel', click: () => popup.dialog('close') },
      ],
      {
        width: 600,
        height: compose ? 560 : 400,
        close: () => {
          closed = true;
          popup.remove();
        },
      }
    );

    audience.add(accept).on('change', update);
    password.on('input', update);
    update();
    show([], 0);

    function update() {
      const people = audience.val() === 'people';
      // a folder for anyone with the link opens only with a password
      const needPassword = !people && picked && picked.folder;
      audienceNote.text(t(people ? 'followNote' : 'warnPublic'));
      passwordNote.text(t(needPassword ? 'needPassword' : 'passwordNote'));
      acceptRow.toggle(!!terms);
      // the server keeps files in folders only, not in My Drive itself
      folderNote.toggle(!folders.length);
      const can = compose ? picked && !(needPassword && !password.val()) : ready && folders.length && (!terms || accept.prop('checked'));
      popup.parent().find('button.mainaction').prop('disabled', busy || !can);
    }

    function fail(answer) {
      if (closed) return;
      // before the first folder list there is nothing else in the dialog: without this it stays stuck
      if (!ready || (answer && ['signedOut', 'errSignIn'].includes(answer.error))) signedOut();
      if (answer && answer.error !== 'signedOut') say([t(answer.error || 'errGeneric'), answer.entry].filter(Boolean).join(' '), 'error');
    }

    function signedOut() {
      ready = false;
      picked = null;
      terms = false;
      accept.prop('checked', false);
      password.val('');
      // detach, not empty: the controls keep their handlers for the next sign-in
      body.children().detach();
      body.append(el('p').append(el('button', { type: 'button', class: 'btn btn-primary' }, t('signIn')).on('click', signIn)));
      update();
    }

    function signIn() {
      call('signin', {}, 'abrdrive.signingIn').then((answer) => {
        if (closed) return;
        body.children().detach();
        body.append(
          el('p', {}, t('signInCode')),
          el('p', { dir: 'ltr' }).append(el('strong', {}, answer.code)),
          el('p').append(el('a', { href: answer.url, target: '_blank', rel: 'noopener noreferrer' }, t('openSignIn'))),
          el('p', { class: 'hint' }, t('signInWait'))
        );
        poll(answer.wait);
      }).catch(fail);
    }

    function poll(seconds) {
      setTimeout(() => {
        if (closed) return;
        call('poll').then((answer) => (answer.done ? show([], 0) : poll(answer.wait))).catch(fail);
      }, seconds * 1000);
    }

    // Shows a page of the last folder in `next`; the dialog stays where it is when that fails.
    function show(next, nextPage) {
      const mine = ++turn;
      const here = next[next.length - 1];
      call('browse', { _box: here ? here.path : '', _page: nextPage }, 'loading').then((answer) => {
        if (closed || mine !== turn) return;
        if (!ready) signedIn(answer.email);
        folders = next;
        page = nextPage;
        if ('terms' in answer) showTerms(answer.terms);
        if (page === 0) {
          picked = null;
          list.empty();
          path.text(pathText());
          if (here) list.append(row(t('up'), () => show(folders.slice(0, -1), 0)));
          if (here && compose) list.append(pickRow(t('shareThisFolder'), here));
        }
        const shown = compose ? answer.rows : answer.rows.filter((r) => r.folder);
        shown.forEach((r) => list.append(r.folder ? row(`${r.name} /`, () => show([...folders, r], 0)) : pickRow(r.name, r)));
        if (page === 0 && !shown.length) list.append(el('li', {}, t(compose ? 'noItems' : 'noFolders')));
        // folders come first: a page with a file on it is the last one with folders
        more.toggle(answer.more && shown.length === answer.rows.length);
        update();
      }).catch(fail);
    }

    function signedIn(email) {
      ready = true;
      const signOut = link(t('signOut'), () => call('signout').then(signedOut).catch(fail));
      body.children().detach();
      body.append(el('p').append(el('bdi', {}, email), ' ', signOut), path, list, more);
      if (compose) {
        body.append(field(t('audience'), audience), audienceNote, field(t('expiry'), expiry), field(t('password'), password), passwordNote);
      } else {
        body.append(folderNote, acceptRow);
      }
    }

    const pathText = () => [t('root'), ...folders.map((f) => f.name)].join(' / ');

    function row(text, click) {
      return el('li').append(link(text, click).attr('dir', 'auto'));
    }

    function pickRow(text, item) {
      const li = row(text, () => {
        list.children().removeClass('selected').find('a').removeAttr('aria-pressed');
        li.addClass('selected').find('a').attr('aria-pressed', 'true');
        picked = item;
        update();
      });
      return li;
    }

    // The box above Save: off each time, its links in a new window.
    function showTerms(asked) {
      terms = asked;
      accept.prop('checked', false);
      acceptText.empty();
      if (!terms) return;
      const parts = terms.links ? t('termsCheck').split(/\{(terms|disclaimer)\}/) : [t('termsNoLinks')];
      parts.forEach((part, i) =>
        acceptText.append(i % 2 ? el('a', { href: terms.links[part], target: '_blank', rel: 'noopener noreferrer' }, t(part)) : document.createTextNode(part))
      );
    }

    function run(action, data, busyText, done) {
      busy = true;
      update();
      call(action, data, busyText).then(done).catch(fail).then(() => {
        busy = false;
        accept.prop('checked', false);
        update();
      });
    }

    function share() {
      const item = picked;
      run('share', {
        _id: item.id,
        _compose: rcmail.env.compose_id,
        _folder: item.folder ? 1 : 0,
        _audience: audience.val(),
        _password: password.val(),
        // local midnight of the picked day, as the AbrDrive web app sends it
        _expires: expiry.val() ? new Date(`${expiry.val()}T00:00`).toISOString() : '',
      }, 'abrdrive.inserting', (answer) => {
        const cancelled = closed;
        if (!closed) popup.dialog('close'); // first, so the editor can take the focus
        if (!cancelled && insertLink(answer.link)) say(`${t('inserted')} ${item.name}`, 'confirmation');
        else say(t('errInsert'), 'error');
      });
    }

    function save() {
      const target = folders[folders.length - 1];
      const where = pathText();
      run('save', {
        _uid: rcmail.env.uid,
        _mbox: rcmail.env.mailbox,
        _part: part,
        _box: target.path,
        _accepted: accept.prop('checked') ? 1 : 0,
      }, 'abrdrive.saving', (answer) => {
        if (answer.terms) {
          // turned on since the dialog opened: nothing was sent
          showTerms(answer.terms);
          return say(t('termsNoLinks'), 'notice');
        }
        say(`${t('saved')} ${where}: ${answer.name}`, 'confirmation');
        if (!closed) popup.dialog('close');
      });
    }
  }

  rcmail.addEventListener('init', () => {
    let part = null;
    // the attachment whose menu is open
    rcmail.addEventListener('menu-open', (e) => {
      if (e.props && e.props.menu === 'attachmentmenu') part = e.props.id;
    });
    const compose = rcmail.env.action === 'compose';
    // else Roundcube asks to discard the unsaved message first
    if (compose) rcmail.env.compose_commands.push('plugin.abrdrive');
    rcmail.register_command('plugin.abrdrive', () => openDialog(compose ? null : part), true);
    // Mailvelope has its own editor, out of reach for a link
    if (compose) rcmail.addEventListener('compose-encrypted', (e) => rcmail.enable_command('plugin.abrdrive', !e.active));
  });
})();
