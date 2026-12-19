/* Load venue maps only after the visitor chooses to connect. */
document.addEventListener('click', function(e) {
  const button = e.target.closest && e.target.closest('.foa-map-load');
  if (!button || button.getAttribute('aria-expanded') === 'true') return;
  const box = button.closest('.freedomofassembly-map-preview');
  const map = box && box.querySelector('template.foa-map-template');
  if (!map) return;
  box.appendChild(map.content.cloneNode(true));
  button.setAttribute('aria-expanded','true');
  button.textContent = 'Map loaded';
  button.disabled = true;
  const note = box.querySelector('.foa-map-note');
  if (note) note.hidden = true;
});
(function () {
  'use strict';

  function qs(root, selector) { return root.querySelector(selector); }
  function qsa(root, selector) { return Array.prototype.slice.call(root.querySelectorAll(selector)); }

  function initSlideshow(hero) {
    var slides = qsa(hero, '.freedomofassembly-slide');
    if (slides.length < 2 || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    var container = qs(hero, '.freedomofassembly-slides');
    var interval = parseInt(container.getAttribute('data-interval'), 10) || 6500;
    var duration = parseInt(container.getAttribute('data-duration'), 10) || 1600;
    var motionDuration = interval + duration + 250;
    var index = 0;
    var lastPreset = -1;
    var timer = null;

    var presets = [
      { sx: '0%', sy: '0%', ss: '1.035', ex: '0%', ey: '0%', es: '1.14' },
      { sx: '0%', sy: '0%', ss: '1.15', ex: '0%', ey: '0%', es: '1.045' },
      { sx: '2.8%', sy: '0%', ss: '1.12', ex: '-2.8%', ey: '0%', es: '1.08' },
      { sx: '-2.8%', sy: '0%', ss: '1.12', ex: '2.8%', ey: '0%', es: '1.08' },
      { sx: '0%', sy: '2.6%', ss: '1.12', ex: '0%', ey: '-2.6%', es: '1.075' },
      { sx: '0%', sy: '-2.6%', ss: '1.12', ex: '0%', ey: '2.6%', es: '1.075' },
      { sx: '-2.2%', sy: '-2.0%', ss: '1.13', ex: '2.2%', ey: '2.0%', es: '1.075' },
      { sx: '2.2%', sy: '-2.0%', ss: '1.13', ex: '-2.2%', ey: '2.0%', es: '1.075' },
      { sx: '-2.0%', sy: '2.0%', ss: '1.11', ex: '2.0%', ey: '-2.0%', es: '1.09' },
      { sx: '2.0%', sy: '2.0%', ss: '1.11', ex: '-2.0%', ey: '-2.0%', es: '1.09' }
    ];

    function choosePreset() {
      var next = Math.floor(Math.random() * presets.length);
      if (presets.length > 1 && next === lastPreset) next = (next + 1) % presets.length;
      lastPreset = next;
      return presets[next];
    }

    function prepare(slide, preset) {
      slide.style.setProperty('--freedomofassembly-motion-start-x', preset.sx);
      slide.style.setProperty('--freedomofassembly-motion-start-y', preset.sy);
      slide.style.setProperty('--freedomofassembly-motion-start-scale', preset.ss);
      slide.style.setProperty('--freedomofassembly-motion-end-x', preset.ex);
      slide.style.setProperty('--freedomofassembly-motion-end-y', preset.ey);
      slide.style.setProperty('--freedomofassembly-motion-end-scale', preset.es);
      slide.style.setProperty('--freedomofassembly-motion-duration', motionDuration + 'ms');
      slide.style.setProperty('--freedomofassembly-fade-duration', duration + 'ms');
      slide.classList.remove('is-moving');
      void slide.offsetWidth;
    }

    function activate(nextIndex, initial) {
      var previous = slides[index];
      var next = slides[nextIndex];
      prepare(next, choosePreset());
      next.classList.add('is-active');
      window.requestAnimationFrame(function () {
        window.requestAnimationFrame(function () { next.classList.add('is-moving'); });
      });

      if (!initial && previous !== next) {
        previous.classList.remove('is-active');
        window.setTimeout(function () {
          previous.classList.remove('is-moving');
        }, duration + 80);
      }
      index = nextIndex;
    }

    slides.forEach(function (slide) {
      slide.classList.remove('is-active', 'is-moving');
      slide.style.setProperty('--freedomofassembly-fade-duration', duration + 'ms');
    });
    activate(0, true);

    timer = window.setInterval(function () {
      activate((index + 1) % slides.length, false);
    }, interval);

    document.addEventListener('visibilitychange', function () {
      if (document.hidden && timer) {
        window.clearInterval(timer);
        timer = null;
      } else if (!document.hidden && !timer) {
        timer = window.setInterval(function () {
          activate((index + 1) % slides.length, false);
        }, interval);
      }
    });
  }

  // A request is replayed only after the server explicitly confirms that its
  // nonce was rejected BEFORE the handler performed any lookup or mutation.
  function request(data) {
    var body = new URLSearchParams();
    Object.keys(data).forEach(function (key) { if (Array.isArray(data[key])) { data[key].forEach(function (v) { body.append(key, v); }); } else { body.append(key, data[key]); } });
    return fetch(FreedomOfAssemblyReception.ajaxUrl, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    }).then(function (response) {
      return response.text().then(function (raw) {
        var payload;
        try { payload = JSON.parse(raw); } catch (e) { payload = null; }
        if (!payload || typeof payload.success !== 'boolean' || (response.status === 403 && !(payload.data && payload.data.code === 'freedomofassembly_nonce_expired')) || (response.status >= 500 && !(payload.data && payload.data.code === 'freedomofassembly_technical_failure'))) {
          throw { code: response.status === 403 ? 'http_403' : response.status === 429 ? 'http_429' : response.status >= 500 ? 'http_5xx' : 'invalid_response' };
        }
        return { status: response.status, payload: payload };
      });
    });
  }

  var refreshPromise = null;
  function refreshNonce() {
    if (!refreshPromise) {
      refreshPromise = request({ action: 'freedomofassembly_refresh_public_nonce' }).then(function (result) {
        if (!result.payload.success || !result.payload.data || !result.payload.data.nonce) throw { code: 'refresh_failed' };
        FreedomOfAssemblyReception.nonce = result.payload.data.nonce;
        return FreedomOfAssemblyReception.nonce;
      }).then(function (nonce) { refreshPromise = null; return nonce; }, function () { refreshPromise = null; throw { code: 'refresh_failed' }; });
    }
    return refreshPromise;
  }

  function post(data) {
    data.nonce = FreedomOfAssemblyReception.nonce;
    return request(data).then(function (result) {
      if (result.status === 403 && !result.payload.success && result.payload.data && result.payload.data.code === 'freedomofassembly_nonce_expired') {
        return refreshNonce().then(function (nonce) {
          data.nonce = nonce;
          return request(data).then(function (retry) { return retry.payload; });
        }, function (error) {
          error.reference = result.payload.data.reference;
          throw error;
        });
      }
      return result.payload;
    });
  }

  function cleanEmail(value) {
    return value.replace(/^[\s\u200B\u200C\u200D\u2060\uFEFF]+|[\s\u200B\u200C\u200D\u2060\uFEFF]+$/g, '');
  }

  function submitOnce(form, data) {
    if (form.getAttribute('data-freedomofassembly-busy') === '1') return Promise.reject({ busy: true });
    form.setAttribute('data-freedomofassembly-busy', '1');
    var buttons = qsa(form, '[type="submit"]');
    buttons.forEach(function (button) { button.disabled = true; });
    function release() { form.removeAttribute('data-freedomofassembly-busy'); buttons.forEach(function (button) { button.disabled = false; }); }
    return post(data).then(function (value) { release(); return value; }, function (error) { release(); throw error; });
  }

  function showState(card, className) {
    qsa(card, '.freedomofassembly-rsvp-state').forEach(function (state) {
      var active = state.classList.contains(className);
      state.hidden = !active;
      state.classList.toggle('is-active', active);
    });
    var section = card.closest('.freedomofassembly-rsvp-section');
    if (section) {
      section.classList.toggle('freedomofassembly-rsvp-final-state', className === 'freedomofassembly-state-confirmation' || className === 'freedomofassembly-state-decline');
    }
  }


  function updateAddressLabels(select) {
    var grid = select.closest('.freedomofassembly-address-grid'); if (!grid) return;
    var region = qs(grid, '.freedomofassembly-address-region-label'); var postal = qs(grid, '.freedomofassembly-address-postal-label');
    var labels = { 'United States':['State','ZIP code'], 'Ireland':['County','Eircode'], 'United Kingdom':['County / region','Postcode'], 'Canada':['Province / territory','Postal code'], 'Australia':['State / territory','Postcode'] };
    var pair = labels[select.value] || ['State / province / county / region','Postal code'];
    if (region) region.childNodes[0].nodeValue = pair[0];
    if (postal) postal.childNodes[0].nodeValue = pair[1];
  }

  function initRsvp(card) {
    if (card.closest('.freedomofassembly-event-is-preview') || typeof FreedomOfAssemblyReception === 'undefined') return;
    var eventId = card.getAttribute('data-event-id');
    var lookupForm = qs(card, '.freedomofassembly-lookup-form');
    var responseForm = qs(card, '.freedomofassembly-response-form');
    if (!lookupForm || !responseForm) return;
    var lookupMessage = qs(lookupForm, '.freedomofassembly-form-message');
    var responseMessage = qs(responseForm, '.freedomofassembly-form-message');
    var cached = null;
    var attemptedEmail = null;
    var emailInput = qs(lookupForm, '[name="email"]');
    var storageKey = 'freedomofassembly-v14-retry-' + eventId;
    // Email is kept briefly in this tab only, never in a URL or diagnostic log.
    try {
      var prior = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
      sessionStorage.removeItem(storageKey);
      if (prior && Date.now() - prior.time < 120000 && typeof prior.email === 'string') emailInput.value = prior.email;
    } catch (e) { /* Storage may be disabled; the guest can re-enter their address. */ }

    function freshPage() {
      try { sessionStorage.setItem(storageKey, JSON.stringify({ email: cleanEmail(emailInput.value), time: Date.now() })); } catch (e) {}
      var url = new URL(window.location.href);
      url.searchParams.set('freedomofassembly_refresh', String(Date.now()) + '-' + Math.random().toString(36).slice(2));
      url.hash = 'freedomofassembly-rsvp';
      window.location.replace(url.toString());
    }

    function recovery(message, action, error) {
      if (error && error.busy) return;
      var mutation = action === 'freedomofassembly_submit_rsvp' || action === 'freedomofassembly_submit_referral';
      message.textContent = error && error.code === 'freedomofassembly_unrecognized_email' && error.message ? error.message : mutation ? 'We could not confirm that your request completed. Reopen registration and check your response before submitting again. For referrals, contact us if you are unsure whether the referral was received.' : 'We could not process your request. Please refresh registration and try again.';
      var controls = document.createElement('span');
      controls.className = 'freedomofassembly-recovery-controls';
      var button = document.createElement('button');
      button.type = 'button'; button.className = 'freedomofassembly-button freedomofassembly-button-secondary'; button.textContent = 'Retry Registration';
      button.addEventListener('click', freshPage);
      controls.appendChild(button);
      var contact = document.createElement('a');
      contact.textContent = FreedomOfAssemblyReception.supportEmail || 'the event organizer';
      var assistance = document.createElement('span');
      var referral = action === 'freedomofassembly_submit_referral';
      var isRsvp = card.getAttribute('data-response-mode') === 'rsvp';
      assistance.appendChild(document.createTextNode('If problems persist, please email '));
      assistance.appendChild(contact);
      assistance.appendChild(document.createTextNode(referral ? ' for assistance with your referral.' : (isRsvp ? ', indicating whether you wish to attend or are unable to attend. Our events team will be happy to assist you.' : ' for assistance with your registration.')));
      controls.appendChild(assistance);
      var ref = document.createElement('span'); ref.className = 'freedomofassembly-support-reference'; controls.appendChild(ref);
      message.appendChild(controls);
      // Snapshot the failed request's address; a later edit must not change its identity.
      var submittedAddress = attemptedEmail === null ? cleanEmail(emailInput.value) : attemptedEmail;
      var guestName = cached ? [qs(responseForm, '[name="first_name"]').value, qs(responseForm, '[name="last_name"]').value].filter(Boolean).join(' ') : '';
      var eventTitle = (card.getAttribute('data-event-title') || 'FreedomOfAssembly event').replace(/[\r\n]+/g, ' ').trim();
      function updateContact(reference) {
        var subject = (referral ? 'Referral Assistance' : (isRsvp ? 'RSVP Assistance' : 'Registration Assistance')) + ' – ' + eventTitle;
        var lines = [referral ? 'I am experiencing difficulties submitting an attendee referral online.' : 'I am experiencing difficulties submitting my registration online.', '', 'Name: ' + guestName, 'Email address used: ' + submittedAddress];
        if (isRsvp && !referral) lines.push('', 'Attendance preference (please keep one):', 'Yes, I would like to attend.', 'No, I will be unable to attend.');
        if (reference) lines.push('', 'Support reference: ' + reference);
        if (!FreedomOfAssemblyReception.supportEmail) return;
        contact.href = 'mailto:' + (FreedomOfAssemblyReception.supportEmail || '') + '?subject=' + encodeURIComponent(subject) + '&body=' + encodeURIComponent(lines.join('\r\n'));
      }
      updateContact('');
      function showReference(reference) {
        if (!reference || !/^FreedomOfAssembly-[A-F0-9]{12}$/.test(reference)) return;
        ref.textContent = 'Support reference: ' + reference;
        updateContact(reference);
      }
      if (error && error.reference) showReference(error.reference);
      else if (error && error.code !== 'freedomofassembly_unrecognized_email' && error.code !== 'freedomofassembly_session_expired' && error.code !== 'freedomofassembly_nonce_expired') {
        // Best effort; if the network is unavailable, no reference is invented.
        request({ action: 'freedomofassembly_report_public_failure', request_action: action, failure: error.code || 'network' }).then(function (result) {
          if (result.payload.success && result.payload.data) showReference(result.payload.data.reference);
        }).catch(function () {});
      }
    }

    function showFailure(message, action, payload) {
      message.classList.remove('foa-info');
      var data = payload.data || {};
      if (data.code === 'freedomofassembly_unrecognized_email') {
        recovery(message, action, { code: data.code, message: data.message });
      } else if (data.code === 'freedomofassembly_nonce_expired' || data.code === 'freedomofassembly_session_expired' || data.code === 'freedomofassembly_technical_failure' || !data.message) {
        recovery(message, action, { code: data.code || 'invalid_response', reference: data.reference });
      } else {
        message.textContent = data.message;
      }
    }


    qsa(responseForm, '.freedomofassembly-address-country').forEach(function (select) {
      select.addEventListener('change', function () { updateAddressLabels(select); });
    });

    function setCalendarLinks(data) {
      var google = qs(card, '.freedomofassembly-google-calendar');
      var outlook = qs(card, '.freedomofassembly-outlook-calendar');
      var ics = qs(card, '.freedomofassembly-ics-calendar');
      if (google && data.googleUrl) google.href = data.googleUrl;
      if (outlook && data.outlookUrl) outlook.href = data.outlookUrl;
      if (ics && data.icsUrl) ics.href = data.icsUrl;
    }

    function configureReferral(data) {
      var panel = qs(card, '.freedomofassembly-referral-panel');
      var form = qs(card, '.freedomofassembly-referral-form');
      if (!panel || !form) return;
      var mode = data && data.referralMode ? data.referralMode : 'neither';
      var available = !!(data && data.referralAvailable);
      panel.hidden = !available || mode === 'neither';
      panel.setAttribute('data-referral-mode', mode);
      var token = qs(form, '[name="invitee_token"]');
      if (token) token.value = data && data.token ? data.token : '';
      var summary = qs(panel, '.freedomofassembly-referral-summary');
      // v1.3.01: match the referral disclosure to the actual rendered confirmation
      // copy, rather than relying on a CSS variable that a theme may override.
      if (summary && window.getComputedStyle) {
        var confirmationCopy = qs(card, '.freedomofassembly-state-confirmation p:not(.freedomofassembly-confirmation-icon)') || qs(card, '.freedomofassembly-state-decline p');
        if (confirmationCopy) {
          var referralTextColor = window.getComputedStyle(confirmationCopy).color;
          if (referralTextColor) {
            summary.style.setProperty('color', referralTextColor, 'important');
            summary.style.setProperty('-webkit-text-fill-color', referralTextColor, 'important');
          }
        }
      }
      var explainer = qs(panel, '.freedomofassembly-referral-explainer');
      var submit = qs(panel, '.freedomofassembly-referral-submit');
      var reasonWrap = qs(panel, '.freedomofassembly-referral-reason');
      var reasonLabel = qs(panel, '.freedomofassembly-referral-reason-label');
      var reasonInput = qs(panel, '[name="referral_reason"]');
      var reasonHelp = qs(panel, '.freedomofassembly-referral-reason-help');
      var reasonEnabled = !!(data && data.reasonEnabled);
      var reasonRequired = !!(data && data.reasonRequired);
      if (reasonWrap) reasonWrap.hidden = !reasonEnabled;
      if (reasonLabel) reasonLabel.textContent = (data && data.reasonQuestion) ? data.reasonQuestion : (mode === 'nominate' ? 'Reason for nominating this person' : 'Reason for inviting this person');
      if (reasonInput) reasonInput.required = reasonEnabled && reasonRequired;
      if (reasonHelp) reasonHelp.hidden = !(reasonEnabled && reasonRequired);
      if (mode === 'nominate') {
        if (summary) summary.textContent = 'Nominate an attendee';
        if (explainer) explainer.textContent = 'Provide the business contact details below. The nomination will be reviewed before any invitation is sent.';
        if (submit) submit.textContent = 'Submit nomination';
      } else if (mode === 'invite') {
        if (summary) summary.textContent = 'Invite an attendee';
        if (explainer) explainer.textContent = 'Provide the business contact details below. If space remains, the person will be added to the event list and receive an invitation by email.';
        if (submit) submit.textContent = 'Send invitation';
      }
    }

    function populateForm(data) {
      cached = data;
      qs(responseForm, '[name="invitee_token"]').value = data.token || '';
      qs(responseForm, '[name="first_name"]').value = data.firstName || '';
      qs(responseForm, '[name="last_name"]').value = data.lastName || '';
      qs(responseForm, '[name="organization"]').value = data.organization || '';
      var answers = data.additionalAnswers || {};
      Object.keys(answers).forEach(function (key) {
        var value = answers[key];
        if (value && typeof value === 'object' && !Array.isArray(value)) {
          Object.keys(value).forEach(function (part) {
            var el = qs(responseForm, '[name="additional[' + key + '][' + part + ']"]');
            if (el) el.value = value[part] || '';
          });
        } else if (Array.isArray(value)) {
          qsa(responseForm, '[name="additional[' + key + '][]"]').forEach(function (el) { el.checked = value.indexOf(el.value) !== -1; });
        } else {
          var el = qs(responseForm, '[name="additional[' + key + ']"]');
          if (el) {
            if (el.type === 'radio' || el.type === 'checkbox') {
              qsa(responseForm, '[name="additional[' + key + ']"]').forEach(function (x) { x.checked = x.value === String(value); });
            } else {
              el.value = value || '';
            }
          }
        }
      });
      qsa(responseForm, '[name="rsvp_status"]').forEach(function (radio) { radio.checked = radio.value === data.status; });
      qsa(responseForm, '.freedomofassembly-attending-only').forEach(function (field) { field.hidden = data.status !== 'attending'; });
      qsa(responseForm, '.freedomofassembly-address-country').forEach(updateAddressLabels);
      var returning = qs(card, '.freedomofassembly-returning-message');
      returning.textContent = data.returningMessage || '';
      returning.hidden = !data.returningMessage;
      qs(card, '.freedomofassembly-welcome-message').textContent = data.welcomeMessage || '';
      setCalendarLinks(data);
      configureReferral(data);
    }

    function showCurrentState(data) {
      populateForm(data);
      if (data.status === 'attending' && card.getAttribute('data-response-mode') === 'rsvp') {
        showState(card, 'freedomofassembly-state-confirmation');
      } else if (data.status === 'not_attending') {
        showState(card, 'freedomofassembly-state-decline');
      } else {
        showState(card, 'freedomofassembly-state-form');
        qs(responseForm, '[name="first_name"]').focus();
      }
    }

    lookupForm.addEventListener('submit', function (event) {
      event.preventDefault();
      if (lookupForm.getAttribute('data-freedomofassembly-busy') === '1') return;
      var email = cleanEmail(emailInput.value);
      emailInput.value = email;
      if (!email) return;
      attemptedEmail = email;
      lookupMessage.classList.remove('foa-info');
      lookupMessage.textContent = FreedomOfAssemblyReception.labels.working;
      submitOnce(lookupForm, { action: 'freedomofassembly_lookup_invitee', nonce: FreedomOfAssemblyReception.nonce, event_id: eventId, email: email, foa_wait: lookupForm.querySelector("[name=foa_wait]:checked") ? 1 : 0 })
        .then(function (payload) {
          if (!payload.success) {
            showFailure(lookupMessage, 'freedomofassembly_lookup_invitee', payload);
            return;
          }
          if (payload.data && payload.data.verificationRequired) { lookupMessage.classList.add('foa-info'); lookupMessage.textContent = payload.data.message; if(payload.data.capacityFull){qs(lookupForm,'button[type=submit]').textContent='Manage existing registration';} return; }
          lookupMessage.textContent = '';
          showCurrentState(payload.data);
        })
        .catch(function (error) { recovery(lookupMessage, 'freedomofassembly_lookup_invitee', error || {}); });
    });

    qsa(responseForm, '[name="rsvp_status"]').forEach(function (radio) {
      radio.addEventListener('change', function () {
        qsa(responseForm, '.freedomofassembly-attending-only').forEach(function (field) { field.hidden = radio.checked && radio.value !== 'attending'; });
      });
    });

    responseForm.addEventListener('submit', function (event) {
      event.preventDefault();
      if (responseForm.getAttribute('data-freedomofassembly-busy') === '1') return;
      // RSVP events use radio buttons, while interest/connect/custom forms
      // use a hidden status value. Accept either control type.
      var selected = qs(responseForm, '[name="rsvp_status"]:checked') ||
        qs(responseForm, 'input[type="hidden"][name="rsvp_status"]');
      if (!selected || !selected.value) {
        responseMessage.textContent = 'Please select a response.';
        return;
      }
      responseMessage.textContent = FreedomOfAssemblyReception.labels.working;
      var submitData = { action: 'freedomofassembly_submit_rsvp', nonce: FreedomOfAssemblyReception.nonce, event_id: eventId };
      new FormData(responseForm).forEach(function (value, key) {
        if (Object.prototype.hasOwnProperty.call(submitData, key)) {
          if (!Array.isArray(submitData[key])) submitData[key] = [submitData[key]];
          submitData[key].push(value);
        } else {
          submitData[key] = value;
        }
      });
      submitOnce(responseForm, submitData).then(function (payload) {
        if (!payload.success) {
          showFailure(responseMessage, 'freedomofassembly_submit_rsvp', payload);
          return;
        }
        responseMessage.textContent = '';
        var mailNotice = qs(card, '.freedomofassembly-alpha-email-notice');
        if (mailNotice) mailNotice.textContent = payload.data.emailNotice || '';
        cached.status = payload.data.status;
        cached.googleUrl = payload.data.googleUrl;
        cached.outlookUrl = payload.data.outlookUrl;
        cached.icsUrl = payload.data.icsUrl;
        cached.manageUrl = payload.data.manageUrl;
        cached.referralMode = payload.data.referralMode;
        cached.referralAvailable = payload.data.referralAvailable;
        cached.capacityReached = payload.data.capacityReached;
        setCalendarLinks(cached);
        configureReferral(cached);
        if (payload.data.status === 'attending') {
          showState(card, 'freedomofassembly-state-confirmation');
        } else {
          showState(card, 'freedomofassembly-state-decline');
        }
      }).catch(function (error) { recovery(responseMessage, 'freedomofassembly_submit_rsvp', error || {}); });
    });

    var referralForm = qs(card, '.freedomofassembly-referral-form');
    if (referralForm) {
      referralForm.addEventListener('submit', function (event) {
        event.preventDefault();
        if (referralForm.getAttribute('data-freedomofassembly-busy') === '1') return;
        var referralMessage = qs(referralForm, '.freedomofassembly-referral-message');
        var ack = qs(referralForm, '[name="business_purpose_acknowledged"]');
        if (ack && !ack.checked) {
          referralMessage.textContent = 'Please confirm the business-purpose and contact-information acknowledgement before submitting.';
          return;
        }
        var referralEmail = qs(referralForm, '[name="referral_email"]');
        referralEmail.value = cleanEmail(referralEmail.value);
        var referralFirst = qs(referralForm, '[name="referral_first_name"]');
        var referralLast = qs(referralForm, '[name="referral_last_name"]');
        var referralOrganization = qs(referralForm, '[name="referral_organization"]');
        if (!referralFirst.value.trim() || !referralLast.value.trim() || !referralOrganization.value.trim() || !referralEmail.value.trim()) {
          referralMessage.textContent = 'Please provide the attendee’s first name, last name, company / organization and business email address.';
          return;
        }
        var referralReason = qs(referralForm, '[name="referral_reason"]');
        if (referralReason && referralReason.required && !referralReason.value.trim()) {
          referralMessage.textContent = 'Please provide the requested reason before submitting.';
          referralReason.focus();
          return;
        }
        referralMessage.textContent = FreedomOfAssemblyReception.labels.working;
        var submitData = { action: 'freedomofassembly_submit_referral', nonce: FreedomOfAssemblyReception.nonce, event_id: eventId };
        new FormData(referralForm).forEach(function (value, key) { submitData[key] = value; });
        submitOnce(referralForm, submitData).then(function (payload) {
          if (!payload.success) {
            showFailure(referralMessage, 'freedomofassembly_submit_referral', payload);
            if (payload.data && payload.data.message && payload.data.message.indexOf('reached its current capacity') !== -1) {
              var panel = qs(card, '.freedomofassembly-referral-panel');
              if (panel && panel.getAttribute('data-referral-mode') === 'invite') panel.hidden = true;
            }
            return;
          }
          referralMessage.textContent = payload.data && payload.data.message ? payload.data.message : 'Thank you. Your referral has been submitted.';
          var keepToken = qs(referralForm, '[name="invitee_token"]').value;
          referralForm.reset();
          qs(referralForm, '[name="invitee_token"]').value = keepToken;
        }).catch(function (error) { recovery(referralMessage, 'freedomofassembly_submit_referral', error || {}); });
      });
    }

    qsa(card, '.freedomofassembly-update-response').forEach(function (button) {
      button.addEventListener('click', function () {
        if (!cached) {
          showState(card, 'freedomofassembly-state-lookup');
          return;
        }
        showState(card, 'freedomofassembly-state-form');
        qs(responseForm, '[name="first_name"]').focus();
      });
    });

    var startOver = qs(card, '.freedomofassembly-start-over');
    if (startOver) {
      startOver.addEventListener('click', function () {
        cached = null;
        attemptedEmail = null;
        lookupForm.reset();
        responseForm.reset();
        var referralPanel = qs(card, '.freedomofassembly-referral-panel');
        if (referralPanel) referralPanel.hidden = true;
        var referralFormReset = qs(card, '.freedomofassembly-referral-form');
        if (referralFormReset) referralFormReset.reset();
        showState(card, 'freedomofassembly-state-lookup');
        qs(lookupForm, '[name="email"]').focus();
      });
    }

    if (FreedomOfAssemblyReception.manageToken) {
      lookupMessage.classList.remove('foa-info');
      lookupMessage.textContent = FreedomOfAssemblyReception.labels.working;
      submitOnce(lookupForm, { action: 'freedomofassembly_manage_invitee', nonce: FreedomOfAssemblyReception.nonce, event_id: eventId, manage_token: FreedomOfAssemblyReception.manageToken })
        .then(function (payload) {
          if (!payload.success) {
            showFailure(lookupMessage, 'freedomofassembly_manage_invitee', payload);
            return;
          }
          lookupMessage.textContent = '';
          showCurrentState(payload.data);
        })
        .catch(function (error) { recovery(lookupMessage, 'freedomofassembly_manage_invitee', error || {}); });
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    qsa(document, '.freedomofassembly-hero').forEach(initSlideshow);
    qsa(document, '.freedomofassembly-rsvp-card').forEach(initRsvp);
  });
})();

(function () {
  'use strict';
  function init() {
    document.querySelectorAll('.foa-sponsor-carousel').forEach(track => {
      if (track.dataset.foaReady) return;
      track.dataset.foaReady = '1';
      const hint = track.nextElementSibling;
      const controls = document.createElement('div');
      controls.className = 'foa-sponsor-controls';
      controls.hidden = true;
      controls.setAttribute('role', 'group');
      controls.setAttribute('aria-label', (track.getAttribute('aria-label') || 'Sponsors') + ' carousel controls');
      track.after(controls);
      const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
      const rtl = getComputedStyle(track).direction === 'rtl';
      const max = () => Math.max(0, track.scrollWidth - track.clientWidth);
      const position = () => Math.abs(track.scrollLeft);
      const go = x => track.scrollTo({left: (rtl ? -1 : 1) * x, behavior: reduced.matches ? 'auto' : 'smooth'});
      let overflow = false, timer = null, paused = false, hover = false, focus = false, positions = [];
      let pagination = null;
      const step = d => {
        if (!overflow) return;
        const x = position();
        const target = d > 0 ? positions.find(p => p > x + 2) : positions.slice().reverse().find(p => p < x - 2);
        go(target === undefined ? (d > 0 ? 0 : max()) : target);
      };
      const btn = (parent, label, fn) => {
        const b = document.createElement('button');
        b.type = 'button'; b.textContent = label;
        b.addEventListener('click', fn);
        parent.append(b);
        return b;
      };
      if (track.dataset.arrows === '1') {
        btn(controls, 'Previous sponsors', () => step(-1));
        btn(controls, 'Next sponsors', () => step(1));
      }
      if (track.dataset.dots === '1') {
        pagination = document.createElement('span');
        pagination.className = 'foa-sponsor-pagination';
        controls.append(pagination);
      }
      if (track.dataset.auto === '1') {
        const pause = btn(controls, 'Pause rotation', () => {
          paused = !paused;
          pause.textContent = paused ? 'Resume rotation' : 'Pause rotation';
          pause.setAttribute('aria-pressed', String(paused));
          syncTimer();
        });
        pause.setAttribute('aria-pressed', 'false');
      }
      function syncTimer() {
        const running = overflow && track.dataset.auto === '1' && !paused && !hover && !focus && !reduced.matches && !document.hidden;
        if (!running && timer !== null) { clearInterval(timer); timer = null; }
        if (running && timer === null) timer = setInterval(() => step(1), Math.max(2, Math.min(30, Number(track.dataset.speed) || 5)) * 1000);
      }
      function activeDot() {
        if (!pagination || !positions.length) return;
        const current = positions.reduce((best, p, i) => Math.abs(p - position()) < Math.abs(positions[best] - position()) ? i : best, 0);
        Array.from(pagination.children).forEach((b, i) => {
          if (i === current) b.setAttribute('aria-current', 'true'); else b.removeAttribute('aria-current');
        });
      }
      function measure() {
        overflow = track.clientWidth > 0 && max() > 2;
        controls.hidden = !overflow || !controls.children.length;
        if (hint && hint.classList.contains('foa-sponsor-scroll-hint')) hint.hidden = !overflow;
        track.tabIndex = overflow ? 0 : -1;
        if (!overflow) { syncTimer(); return; }
        // Map actual logo positions to distinct scroll destinations, not estimated widths.
        const box = track.getBoundingClientRect();
        const next = [0, ...Array.from(track.children).map(el => {
          const rect = el.getBoundingClientRect();
          return Math.max(0, Math.min(max(), Math.round(position() + (rtl ? box.right - rect.right : rect.left - box.left))));
        }), max()].sort((a, b) => a - b).filter((p, i, arr) => i === 0 || p - arr[i-1] > 2);
        const changed = next.join(',') !== positions.join(',');
        positions = next;
        if (pagination && changed) {
          pagination.replaceChildren();
          positions.forEach((p, i) => {
            const b = btn(pagination, String(i + 1), () => go(p));
            b.setAttribute('aria-label', 'Sponsor position ' + (i + 1));
          });
        }
        activeDot(); syncTimer();
      }
      [track, controls].forEach(el => {
        el.addEventListener('mouseenter', () => {hover = true; syncTimer();});
        el.addEventListener('mouseleave', () => {hover = false; syncTimer();});
        el.addEventListener('focusin', () => {focus = true; syncTimer();});
        el.addEventListener('focusout', e => {focus = track.contains(e.relatedTarget) || controls.contains(e.relatedTarget); syncTimer();});
      });
      track.addEventListener('scroll', activeDot, {passive:true});
      window.addEventListener('resize', measure, {passive:true});
      window.addEventListener('load', measure);
      track.querySelectorAll('img').forEach(img => img.addEventListener('load', measure));
      document.addEventListener('visibilitychange', syncTimer);
      if (reduced.addEventListener) reduced.addEventListener('change', syncTimer);
      if (window.ResizeObserver) {
        const observer = new ResizeObserver(measure);
        observer.observe(track);
        Array.from(track.children).forEach(el => observer.observe(el));
      }
      measure();
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
