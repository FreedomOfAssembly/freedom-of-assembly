(function ($) {
  'use strict';

  $(function () {
    var heroFrame;
    var lastTokenField = null;

    $('#freedomofassembly-select-hero-images').on('click', function (event) {
      event.preventDefault();
      if (heroFrame) { heroFrame.open(); return; }
      heroFrame = wp.media({ title: 'Select up to 12 slideshow images', button: { text: 'Use these images' }, library: { type: 'image' }, multiple: true });
      heroFrame.on('select', function () {
        var selection = heroFrame.state().get('selection').toJSON().slice(0, 12);
        var ids = selection.map(function (item) { return item.id; });
        $('#freedomofassembly_hero_image_ids').val(ids.join(',')).trigger('change');
        var preview = $('#freedomofassembly-hero-preview').empty();
        selection.forEach(function (item) {
          var url = item.sizes && item.sizes.thumbnail ? item.sizes.thumbnail.url : item.url;
          $('<img>', { src: url, 'data-id': item.id, alt: '' }).appendTo(preview);
        });
      });
      heroFrame.open();
    });

    $('#freedomofassembly-clear-hero-images').on('click', function (event) {
      event.preventDefault();
      $('#freedomofassembly_hero_image_ids').val('').trigger('change');
      $('#freedomofassembly-hero-preview').empty();
    });

    $('.freedomofassembly-select-logo').on('click', function (event) {
      event.preventDefault();
      var button = $(this);
      var target = $(button.data('target'));
      var preview = $(button.data('preview'));
      var frame = wp.media({ title: button.data('title') || 'Select image', button: { text: button.data('button') || 'Use this image' }, library: { type: 'image' }, multiple: false });
      frame.on('select', function () {
        var item = frame.state().get('selection').first().toJSON();
        var previewUrl = item.sizes && item.sizes.medium ? item.sizes.medium.url : item.url;
        target.val(item.id).attr('data-url', item.url).trigger('change');
        preview.empty().append($('<img>', { src: previewUrl, alt: '' }));
        updateEmailPreview();
      });
      frame.open();
    });

    $('.freedomofassembly-clear-logo').on('click', function (event) {
      event.preventDefault();
      $($(this).data('target')).val('').attr('data-url', '').trigger('change');
      $($(this).data('preview')).empty();
      updateEmailPreview();
    });

    $('.freedomofassembly-settings-form').on('focus', 'input[type="text"], input[type="email"], input[type="url"], textarea', function () {
      lastTokenField = this;
    });

    $(document).on('click', '.freedomofassembly-token-chip', function () {
      var token = String($(this).data('token') || '');
      if (!token) { return; }
      if (lastTokenField && document.body.contains(lastTokenField) && !lastTokenField.disabled && !lastTokenField.readOnly) {
        var value = lastTokenField.value || '';
        var start = typeof lastTokenField.selectionStart === 'number' ? lastTokenField.selectionStart : value.length;
        var end = typeof lastTokenField.selectionEnd === 'number' ? lastTokenField.selectionEnd : value.length;
        lastTokenField.value = value.slice(0, start) + token + value.slice(end);
        lastTokenField.focus();
        if (typeof lastTokenField.setSelectionRange === 'function') { lastTokenField.setSelectionRange(start + token.length, start + token.length); }
        $(lastTokenField).trigger('input');
      } else if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(token); }
    });

    var eventDesigner = $('#freedomofassembly-event-settings-designer');
    if (eventDesigner.length) {
      var previewTimer = null;
      var previewRequest = null;
      var previewToken = eventDesigner.attr('data-preview-token') || '';
      var previewFrame = document.getElementById('freedomofassembly-event-preview-frame');
      var previewShell = $('#freedomofassembly-event-preview-shell');
      var previewForm = $('.freedomofassembly-event-settings-form').first();

      function refreshActualEventPreview() {
        if (!previewFrame || !previewForm.length) { return; }
        var data = new FormData(previewForm[0]);
        // Do not mutate saved textarea values or the editor's dirty flag merely
        // to refresh the live preview.
        if(window.tinymce&&Array.isArray(window.tinymce.editors))window.tinymce.editors.forEach(function(ed){
          var el=document.getElementById(ed.id);
          if(el&&el.form===previewForm[0]&&el.name&&ed.initialized&&!ed.isHidden())data.set(el.name,ed.getContent());
        });
        data.set('action', 'freedomofassembly_refresh_event_preview');
        data.set('nonce', eventDesigner.attr('data-preview-nonce') || '');
        data.set('preview_state', $('#freedomofassembly-event-preview-state').val() || 'lookup');
        data.set('preview_token', previewToken);
        previewShell.addClass('is-loading');
        if (previewRequest && typeof previewRequest.abort === 'function') { previewRequest.abort(); }
        previewRequest = $.ajax({
          url: eventDesigner.attr('data-ajax-url') || window.ajaxurl,
          method: 'POST',
          data: data,
          processData: false,
          contentType: false,
          dataType: 'json'
        }).done(function (response) {
          if (response && response.success && response.data && response.data.url) {
            previewToken = response.data.token || previewToken;
            previewFrame.src = response.data.url;
          } else {
            previewShell.removeClass('is-loading').addClass('has-error');
          }
        }).fail(function (xhr, status) {
          if (status !== 'abort') { previewShell.removeClass('is-loading').addClass('has-error'); }
        });
      }

      function scheduleActualEventPreview() {
        window.clearTimeout(previewTimer);
        previewTimer = window.setTimeout(refreshActualEventPreview, 450);
      }

      $(previewFrame).on('load', function () {
        previewShell.removeClass('is-loading has-error');
      });
      eventDesigner.on('input change', '.freedomofassembly-event-settings-form input, .freedomofassembly-event-settings-form textarea, .freedomofassembly-event-settings-form select', scheduleActualEventPreview);
      $('#freedomofassembly-event-preview-state').on('change', refreshActualEventPreview);
      $(document).on('click', '.freedomofassembly-preview-width', function () {
        $('.freedomofassembly-preview-width').removeClass('is-active');
        $(this).addClass('is-active');
        previewShell.toggleClass('is-mobile', $(this).data('width') === 'mobile');
      });
      refreshActualEventPreview();
    }

    var designer = $('#freedomofassembly-email-designer');
    if (!designer.length) { return; }

    var previewData = {};
    try {
      previewData = JSON.parse(designer.attr('data-preview') || '{}');
    } catch (error) {
      previewData = {};
    }

    function fieldValue(name, fallback) {
      var field = $('.freedomofassembly-email-designer-form [name="' + name + '"]').first();
      if (!field.length) { return fallback || ''; }
      var value = field.val();
      return value === undefined || value === null || value === '' ? (fallback || '') : String(value);
    }

    function escapeHtml(value) {
      return String(value || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    }

    function brandNoWrapHtml(value) {
      return String(value || '').split(/(<[^>]+>)/g).map(function (part) {
        if (!part || part.charAt(0) === '<') { return part; }
        return part
          .split('the event organizer').join('<span style="white-space:nowrap">the event organizer</span>')
          .split('secondary organizer').join('<span style="white-space:nowrap">secondary organizer</span>');
      }).join('');
    }

    function brandTextHtml(value) {
      return brandNoWrapHtml(escapeHtml(value));
    }

    function tokenValues(htmlMode) {
      var privacyUrl = previewData.privacyLink || '';
      var privacyText = previewData.privacyLinkText || 'Privacy Notice';
      var termsUrl = previewData.termsLink || '';
      var termsText = previewData.termsLinkText || 'Terms of Use';
      var websiteUrl = previewData.groupWebsite || '';
      var websiteText = previewData.groupWebsiteText || 'website';
      var replyEmail = fieldValue('reply_to_email', previewData.replyToEmail || '');
      var values = {
        '{first_name}': 'Alex',
        '{last_name}': 'Morgan',
        '{full_name}': 'Alex Morgan',
        '{organization}': 'Example Aviation',
        '{email}': 'alex.morgan@example.com',
        '{event_name}': previewData.eventName || '',
        '{event_date}': previewData.eventDate || '',
        '{event_time}': previewData.eventTime || '',
        '{venue}': previewData.venue || '',
        '{event_address}': previewData.eventAddress || '',
        '{rsvp_link}': previewData.eventLink || '',
        '{event_link}': previewData.eventLink || '',
        '{manage_rsvp_link}': previewData.manageLink || previewData.eventLink || '',
        '{unsubscribe_link}': previewData.unsubscribeLink || '',
        '{google_calendar_link}': previewData.googleCalendarLink || '',
        '{outlook_calendar_link}': previewData.outlookCalendarLink || '',
        '{ics_link}': previewData.icsLink || '',
        '{privacy_link}': privacyUrl,
        '{privacy_notice}': privacyText,
        '{terms_of_use}': termsText,
        '{terms_link}': termsUrl,
        '{group_website}': websiteText,
        '{website_link}': websiteUrl,
        '{reply_to_email}': replyEmail
      };

      if (!htmlMode) { return values; }

      Object.keys(values).forEach(function (token) {
        if (token === '{privacy_link}' || token === '{privacy_notice}') {
          values[token] = '<a href="' + escapeHtml(privacyUrl) + '" style="color:inherit;text-decoration:underline">' + escapeHtml(privacyText) + '</a>';
        } else if (token === '{terms_of_use}' || token === '{terms_link}') {
          values[token] = '<a href="' + escapeHtml(termsUrl) + '" style="color:inherit;text-decoration:underline">' + escapeHtml(termsText) + '</a>';
        } else if (token === '{group_website}') {
          values[token] = escapeHtml(websiteText);
        } else if (token === '{website_link}') {
          values[token] = escapeHtml(websiteUrl);
        } else {
          values[token] = escapeHtml(values[token]);
        }
      });
      return values;
    }

    function replaceTokens(value, htmlMode) {
      var result = String(value || '');
      var values = tokenValues(Boolean(htmlMode));
      Object.keys(values).forEach(function (token) {
        result = result.split(token).join(values[token]);
      });
      result = result.replace(/\{[a-zA-Z0-9_]+\}/g, '');
      return result;
    }

    function greetingHtml(type) {
      var mode = fieldValue(type + '_greeting_mode', type === 'invitation' ? 'first_name' : 'none');
      if (mode === 'none') { return ''; }
      var template = mode === 'custom' ? fieldValue(type + '_greeting', '') : '{first_name},';
      var rendered = replaceTokens(template, false).replace(/^\s+|\s+$/g, '');
      if (!rendered.replace(/[^A-Za-z0-9]/g, '')) { return ''; }
      return '<p>' + escapeHtml(rendered) + '</p>';
    }

    function formatEditorBody(value) {
      var html = String(value || '').trim();
      if (!html) { return ''; }
      if (/<[a-z][\s\S]*>/i.test(html)) { return html; }
      return html.split(/\n\s*\n/).map(function (paragraph) {
        return '<p>' + paragraph.replace(/\n/g, '<br>') + '</p>';
      }).join('');
    }

    function legalHtml(value) {
      return replaceTokens(formatEditorBody(value), true);
    }

    function updateEmailPreview() {
      if (!designer.length) { return; }

      var type = $('#freedomofassembly-email-preview-type').val() || 'invitation';
      var isConfirmation = type === 'confirmation';
      var isReminder = type === 'reminder';
      var subjectName = isReminder ? 'reminder_subject' : (isConfirmation ? 'confirmation_subject' : 'invitation_subject');
      var headingName = isReminder ? 'reminder_heading' : (isConfirmation ? 'confirmation_heading' : 'invitation_heading');
      var bodyName = isReminder ? 'reminder_body' : (isConfirmation ? 'confirmation_body' : 'invitation_body');
      var buttonName = isReminder ? 'reminder_button_text' : (isConfirmation ? 'confirmation_button_text' : 'invitation_button_text');
      var postButtonName = isConfirmation ? 'confirmation_post_rsvp' : 'invitation_post_rsvp';

      var subject = replaceTokens(fieldValue(subjectName, ''), false);
      var heading = replaceTokens(fieldValue(headingName, ''), false);
      var rawBody = fieldValue(bodyName, '');
      var bodyHtml = (isReminder ? '' : greetingHtml(isConfirmation ? 'confirmation' : 'invitation')) + formatEditorBody(rawBody);
      bodyHtml = brandNoWrapHtml(replaceTokens(bodyHtml, true));

      var buttonText = replaceTokens(fieldValue(buttonName, (isConfirmation || isReminder) ? 'View or change RSVP' : 'RSVP'), false);
      var instructionsHtml = isConfirmation ? brandNoWrapHtml(replaceTokens(formatEditorBody(fieldValue('confirmation_instructions', '')), true)) : '';
      var optionalPostHtml = brandNoWrapHtml(replaceTokens(formatEditorBody(fieldValue(postButtonName, '')), true));
      var postButtonHtml = instructionsHtml + optionalPostHtml;
      var signoff = brandNoWrapHtml(replaceTokens(formatEditorBody(fieldValue('email_signoff', '')), true));
      var legal = brandNoWrapHtml(legalHtml(previewData.legalDisclaimer || ''));
      var unsubscribeHtml = '';
      if ((!isConfirmation || isReminder) && previewData.unsubscribeEnabled) {
        unsubscribeHtml = '<p style="margin:0 0 12px"><a href="' + escapeHtml(previewData.unsubscribeLink || '#') + '" style="color:inherit;text-decoration:underline">' + escapeHtml(previewData.unsubscribeLinkText || 'Unsubscribe from future the event organizer event invitations') + '</a></p>';
      }

      var outerBg = fieldValue('email_outer_background_color', '#f2f4f6');
      var cardBg = fieldValue('email_card_background_color', '#ffffff');
      var headerBg = fieldValue('email_header_background_color', '#061c2b');
      var headerText = fieldValue('email_header_text_color', '#ffffff');
      var headingColor = fieldValue('email_heading_color', '#061c2b');
      var bodyColor = fieldValue('email_body_text_color', '#263746');
      var buttonBg = fieldValue('email_button_background_color', '#00aacc');
      var buttonHover = fieldValue('email_button_hover_color', '#008fa8');
      var buttonTextColor = fieldValue('email_button_text_color', '#ffffff');
      var divider = fieldValue('email_divider_color', '#d9e1e5');
      var footerBg = fieldValue('email_footer_background_color', '#eef1f3');
      var footerText = fieldValue('email_footer_text_color', '#576672');
      var fontStacks = {
        sans: 'Arial, Helvetica, sans-serif',
        humanist: 'Verdana, Geneva, sans-serif',
        serif: 'Georgia, \"Times New Roman\", serif',
        classic_serif: '\"Times New Roman\", Times, serif'
      };
      var fontFaces = {
        sans: 'Arial',
        humanist: 'Verdana',
        serif: 'Georgia',
        classic_serif: 'Times New Roman'
      };
      var headingPreset = fieldValue('email_heading_font', 'sans');
      var headingFont = fontStacks[headingPreset] || fontStacks.sans;
      var headingFace = fontFaces[headingPreset] || fontFaces.sans;
      var bodyFont = fontStacks[fieldValue('email_body_font', 'sans')] || fontStacks.sans;
      var buttonFont = fontStacks[fieldValue('email_button_font', 'sans')] || fontStacks.sans;
      var logoWidth = Math.max(80, Math.min(400, parseInt(fieldValue('email_logo_max_width', '250'), 10) || 250));
      var logoUrl = $('#email_logo_id').attr('data-url') || '';
      var bannerField = '#' + type + '_banner_id';
      var bannerAltField = type + '_banner_alt_text';
      var bannerUrl = $(bannerField).attr('data-url') || '';
      var bannerAlt = escapeHtml(fieldValue(bannerAltField, ''));
      var eventUrl = escapeHtml((isConfirmation || isReminder) ? (previewData.manageLink || previewData.eventLink || '#') : (previewData.eventLink || '#'));
      var venueText = brandTextHtml((previewData.venue || '') + ', ' + (previewData.eventAddress || ''));
      var venueHtml = venueText;

      var headerContent = '<span style="font-size:18px;font-weight:700;color:' + headerText + '"><span style="white-space:nowrap">EVENT ORGANIZER</span> &nbsp; | &nbsp; <span style="white-space:nowrap"></span></span>';
      if (logoUrl) {
        headerContent = '<img src="' + escapeHtml(logoUrl) + '" alt="the event organizer" width="' + logoWidth + '" style="display:block;width:' + logoWidth + 'px;max-width:100%;height:auto;border:0">';
      }

      var banner = bannerUrl ? '<tr><td style="padding:0"><img src="' + escapeHtml(bannerUrl) + '" alt="' + bannerAlt + '" width="600" style="display:block;width:100%;max-width:600px;height:auto;border:0"></td></tr>' : '';
      var button = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:28px 0 0"><tr><td bgcolor="' + buttonBg + '" style="border-radius:3px"><a class="freedomofassembly-email-button" href="' + eventUrl + '" style="display:inline-block;background:' + buttonBg + ';color:' + buttonTextColor + ';text-decoration:none;padding:13px 22px;border-radius:3px;font-weight:700;font-family:' + buttonFont + '">' + brandTextHtml(buttonText) + '</a></td></tr></table>';
      var calendarActions = '';
      if (isConfirmation || isReminder) {
        var calendarLinks = [
          ['Google Calendar', previewData.googleCalendarLink || '#'],
          ['Outlook / Microsoft 365', previewData.outlookCalendarLink || '#'],
          ['Download .ics', previewData.icsLink || '#']
        ];
        calendarActions = '<div style="margin-top:28px"><p style="font-weight:700;margin:0 0 10px;color:' + bodyColor + ';font-family:' + bodyFont + '">Add to your calendar</p><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>';
        calendarLinks.forEach(function (item) {
          calendarActions += '<td style="padding:0 8px 8px 0"><a href="' + escapeHtml(item[1]) + '" style="display:inline-block;border:1px solid ' + divider + ';color:' + bodyColor + ';text-decoration:none;padding:9px 12px;border-radius:3px;font-size:13px;font-weight:700;font-family:' + buttonFont + '">' + escapeHtml(item[0]) + '</a></td>';
        });
        calendarActions += '</tr></table></div>';
      }

      var documentHtml = '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>.freedomofassembly-email-button:hover{background:' + buttonHover + '!important}@media only screen and (max-width:620px){.freedomofassembly-email-pad{padding-left:22px!important;padding-right:22px!important}.freedomofassembly-email-title{font-size:25px!important}}</style></head>' +
        '<body style="margin:0;background:' + outerBg + ';font-family:' + bodyFont + ';color:' + bodyColor + '">' +
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' + outerBg + '"><tr><td align="center" style="padding:28px 12px">' +
        '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:' + cardBg + ';border-collapse:collapse">' +
        '<tr><td align="center" style="background:' + headerBg + ';color:' + headerText + ';padding:24px 32px">' + headerContent + '</td></tr>' + banner +
        '<tr><td class="freedomofassembly-email-pad" style="padding:36px 32px;background:' + cardBg + ';color:' + bodyColor + '">' +
        '<h1 class="freedomofassembly-email-title" style="font-size:28px;line-height:1.2;margin:0 0 18px;color:' + headingColor + ';font-family:' + headingFont + ' !important"><span style="font-family:' + headingFont + ' !important"><font face="' + escapeHtml(headingFace) + '" style="font-family:' + headingFont + ' !important">' + brandTextHtml(heading) + '</font></span></h1>' +
        '<div style="font-size:16px;line-height:1.6;color:' + bodyColor + ';font-family:' + bodyFont + '">' + bodyHtml + '</div>' +
        '<div style="border-top:1px solid ' + divider + ';margin:26px 0 22px"></div>' +
        '<p style="font-weight:700;margin:0 0 3px;color:' + bodyColor + ';font-family:' + bodyFont + '">' + escapeHtml(previewData.eventDate || '') + '</p>' +
        '<p style="font-weight:700;margin:0 0 8px;color:' + bodyColor + ';font-family:' + bodyFont + '">' + escapeHtml(previewData.eventTime || '') + '</p>' +
        '<p style="margin:0;color:' + bodyColor + ';font-family:' + bodyFont + '">' + venueHtml + '</p>' + calendarActions + button +
        (postButtonHtml ? '<div style="margin-top:24px;font-size:14px;line-height:1.55;color:' + bodyColor + ';font-family:' + bodyFont + '">' + postButtonHtml + '</div>' : '') +
        '<div style="margin-top:28px;color:' + bodyColor + ';font-family:' + bodyFont + '">' + signoff + '</div></td></tr>' +
        '<tr><td class="freedomofassembly-email-pad" style="background:' + footerBg + ';padding:18px 32px;font-size:11px;line-height:1.5;color:' + footerText + '">' + unsubscribeHtml + legal + '</td></tr>' +
        '</table></td></tr></table></body></html>';

      $('#freedomofassembly-email-preview-subject').text(subject);
      var frame = document.getElementById('freedomofassembly-email-preview-frame');
      if (frame) { frame.srcdoc = documentHtml; }
    }

    $('.freedomofassembly-email-designer-form').on('focusin input change', '.freedomofassembly-template-card[data-template] input, .freedomofassembly-template-card[data-template] textarea, .freedomofassembly-template-card[data-template] select', function () {
      var template = $(this).closest('.freedomofassembly-template-card').data('template');
      if (template && $('#freedomofassembly-email-preview-type').val() !== template) {
        $('#freedomofassembly-email-preview-type').val(template);
      }
      if (template && $('#freedomofassembly-test-email-type').length) {
        $('#freedomofassembly-test-email-type').val(template);
      }
      updateEmailPreview();
    });
    $('.freedomofassembly-email-designer-form').on('input change', 'input, textarea, select', updateEmailPreview);
    $('#freedomofassembly-email-preview-type').on('change', function () {
      if ($('#freedomofassembly-test-email-type').length) {
        $('#freedomofassembly-test-email-type').val($(this).val());
      }
      updateEmailPreview();
    });
    updateEmailPreview();
  });
})(jQuery);

(function ($) {
  'use strict';
  var noticePresets = [
    {name:'Event communications', text:'We may use the email address provided to send confirmations, reminders, schedule changes and other information relating to this event.'},
    {name:'Invitation status', text:'Submission of this form does not guarantee admission. Attendance may be subject to capacity, eligibility, venue requirements or separate confirmation.'},
    {name:'Guest policy', text:'This invitation is personal and non-transferable. Please do not register additional guests unless the invitation specifically permits you to do so.'},
    {name:'Response changes', text:'If your plans change, please update your response using the link provided in your invitation or contact the event organizer.'},
    {name:'Special accommodations', text:'Please contact the event organizer if you require any special accommodations for this event.'},
    {name:'Limited capacity', text:'Space is limited. Registrations may be subject to confirmation.'},
    {name:'Registration deadline', text:'Please submit your response by [date].'},
    {name:'Venue requirements', text:'Admission may be subject to venue security, identification or other entry requirements. Additional details will be provided where applicable.'},
    {name:'Photography notice', text:'Photography or video recording may take place at this event. Please contact the event organizer before the event if you have any questions or concerns.'}
  ];

  function reindexFields() {
    var index = 0;
    if ($('#freedomofassembly-include-registration-notices').is(':checked')) {
      $('#freedomofassembly-registration-notices-list .freedomofassembly-registration-notice-row').find('[name]').each(function () {
        this.name = this.name.replace(/fields\[\d+\]/, 'fields[' + index + ']');
      });
      index++;
    }
    $('#freedomofassembly-registration-fields-list .freedomofassembly-registration-field-row').each(function () {
      $(this).find('[name]').each(function () {
        this.name = this.name.replace(/fields\[\d+\]/, 'fields[' + index + ']');
      });
      index++;
    });
  }

  function updateOptionsVisibility(row) {
    var type = row.find('select[name$="[type]"]').val() || 'text';
    var show = ['select', 'radio', 'checkboxes'].indexOf(type) !== -1;
    row.find('.freedomofassembly-field-options').toggle(show).find('textarea').prop('disabled', !show);
  }

  function fieldRowChanged(row) {
    var original = row.attr('data-original-hash') || '';
    if (!original) { return true; }
    return row.find(':input').filter(function () {
      if (this.type === 'hidden' || this.type === 'button' || this.type === 'submit') { return false; }
      if (this.type === 'checkbox' || this.type === 'radio') { return this.checked !== this.defaultChecked; }
      if (this.tagName === 'SELECT') { const defaults=[...this.options].filter(o=>o.defaultSelected); const values=(defaults.length?defaults:[this.options[0]]).filter(Boolean).map(o=>o.value); return this.multiple?JSON.stringify([...this.selectedOptions].map(o=>o.value))!==JSON.stringify(defaults.map(o=>o.value)):this.value!==(values[0]||''); }
      return this.value !== this.defaultValue;
    }).length > 0;
  }

  function makeNoticeItem(name, text, selected, custom) {
    var item = $('<div class="freedomofassembly-notice-item"><span class="dashicons dashicons-move" aria-hidden="true"></span><div class="freedomofassembly-notice-control"><label><input type="checkbox" class="freedomofassembly-notice-selected"> <strong class="freedomofassembly-notice-name"></strong></label><textarea class="freedomofassembly-notice-text" rows="2"></textarea><input type="hidden" class="freedomofassembly-notice-name-input"></div></div>');
    item.toggleClass('freedomofassembly-custom-notice-item', !!custom);
    item.find('.freedomofassembly-notice-name').text(name || 'Custom notice');
    item.find('.freedomofassembly-notice-name-input').val(name || 'Custom notice');
    item.find('.freedomofassembly-notice-text').val(text || '');
    item.find('.freedomofassembly-notice-selected').prop('checked', !!selected);
    return item;
  }

  function existingNoticeData() {
    var container = $('#freedomofassembly-registration-notices-list .freedomofassembly-notice-items');
    var options = container.data('existing-options');
    var names = container.data('existing-names');
    if (!Array.isArray(options)) { options = []; }
    if (!Array.isArray(names)) { names = []; }
    return options.map(function (text, i) { return {name:names[i] || 'Custom notice', text:String(text || '')}; });
  }

  function buildNoticeItems() {
    var container = $('#freedomofassembly-registration-notices-list .freedomofassembly-notice-items');
    if (!container.length || container.children().length) { return; }
    var existing = existingNoticeData();
    existing.forEach(function (saved) {
      var preset = noticePresets.filter(function (p) { return p.name === saved.name; })[0];
      container.append(makeNoticeItem(saved.name, saved.text, true, !preset));
    });
    noticePresets.forEach(function (preset) {
      var exists = existing.some(function (saved) { return saved.name === preset.name; });
      if (!exists) { container.append(makeNoticeItem(preset.name, preset.text, false, false)); }
    });
    if ($.fn.sortable) { container.sortable({items:'.freedomofassembly-notice-item', handle:'.dashicons-move', update:prepareNoticeSubmission}); }
    prepareNoticeSubmission();
  }

  function prepareNoticeSubmission() {
    var enabled = $('#freedomofassembly-include-registration-notices').is(':checked');
    var row = $('#freedomofassembly-registration-notices-list .freedomofassembly-registration-notice-row');
    row.find('.freedomofassembly-notice-field-input').prop('disabled', !enabled);
    row.find('.freedomofassembly-notice-item').each(function () {
      var item = $(this), selected = enabled && item.find('.freedomofassembly-notice-selected').is(':checked');
      item.find('.freedomofassembly-notice-text').prop('disabled', !selected);
      item.find('.freedomofassembly-notice-name-input').prop('disabled', !selected);
    });
    reindexFields();
    var fieldIndex = enabled ? 0 : -1;
    if (fieldIndex >= 0) {
      row.find('.freedomofassembly-notice-item').each(function () {
        var item = $(this);
        item.find('.freedomofassembly-notice-text').attr('name','fields['+fieldIndex+'][options][]');
        item.find('.freedomofassembly-notice-name-input').attr('name','fields['+fieldIndex+'][notice_names][]');
      });
    }
  }

  $(document).on('change', '#freedomofassembly-include-registration-notices', function () {
    $('#freedomofassembly-registration-notices-editor').prop('hidden', !this.checked).toggle(this.checked);
    buildNoticeItems();
    prepareNoticeSubmission();
  });
  $(document).on('change', '.freedomofassembly-notice-selected', prepareNoticeSubmission);
  $(document).on('click', '#freedomofassembly-add-custom-notice', function () {
    var container = $('#freedomofassembly-registration-notices-list .freedomofassembly-notice-items');
    container.append(makeNoticeItem('Custom notice', '', true, true));
    prepareNoticeSubmission();
    container.children('.freedomofassembly-notice-item').last().find('textarea').trigger('focus');
  });

  var freedomofassemblyComplianceSubmitting=false, complianceSubmitter=null;
  function submitEventSettings(){var f=$('.freedomofassembly-event-settings-form')[0];if(f&&f.requestSubmit){if(!f.checkValidity()){freedomofassemblyComplianceSubmitting=false;f.reportValidity();return;}f.requestSubmit(complianceSubmitter||undefined);}}
  $('.freedomofassembly-event-settings-form').on('submit',function(e){
    prepareNoticeSubmission();
    if(freedomofassemblyComplianceSubmitting){freedomofassemblyComplianceSubmitting=false;return;}
    complianceSubmitter=e.originalEvent?.submitter||null;
    var changed=false;
    $('#freedomofassembly-registration-fields-list .freedomofassembly-registration-field-row').each(function(){ if (fieldRowChanged($(this))) { changed=true; } });
    if(changed){e.preventDefault();$('#freedomofassembly-compliance-modal').prop('hidden',false);}
  });
  $(document).on('click', '.freedomofassembly-save-registration-field', function () {
    var row = $(this).closest('.freedomofassembly-registration-field-row');
    if (!row.length) { return; }
    if (fieldRowChanged(row)) { $('.freedomofassembly-compliance-check').prop('checked', false); $('#freedomofassembly-compliance-modal').prop('hidden', false); return; }
    complianceSubmitter=null; freedomofassemblyComplianceSubmitting = true; submitEventSettings();
  });
  $(document).on('click','#freedomofassembly-cancel-compliance',function(){$('#freedomofassembly-compliance-modal').prop('hidden',true);});
  $(document).on('click','#freedomofassembly-confirm-compliance',function(){var checks=$('.freedomofassembly-compliance-check');if(checks.filter(':checked').length!==checks.length){window.alert('Please confirm each statement before saving.');return;}$('#freedomofassembly-field-compliance-confirmed').val('1');freedomofassemblyComplianceSubmitting=true;prepareNoticeSubmission();submitEventSettings();});

  $(document).on('click', '#freedomofassembly-add-registration-field', function () {
    var index = $('#freedomofassembly-registration-fields-list .freedomofassembly-registration-field-row').length + ($('#freedomofassembly-include-registration-notices').is(':checked') ? 1 : 0);
    var html = $('#freedomofassembly-registration-field-template').html().replace(/__INDEX__/g, index);
    var row = $(html).appendTo('#freedomofassembly-registration-fields-list'); updateOptionsVisibility(row); reindexFields();
  });
  $(document).on('change', '#freedomofassembly-registration-fields-list select[name$="[type]"]', function () { updateOptionsVisibility($(this).closest('.freedomofassembly-registration-field-row')); });
  $(document).on('click', '.freedomofassembly-remove-registration-field', function () {
    var row = $(this).closest('.freedomofassembly-registration-field-row');
    var label = row.find('input[name$="[label]"]').val() || 'this field';
    if (!window.confirm('Delete "' + label + '"? The field and its saved configuration will be removed when you click Save event settings.')) { return; }
    row.remove(); reindexFields();
  });
  function updateAdditionalFieldsEditor() {
    var enabled = $('#freedomofassembly-use-additional-registration-fields').is(':checked');
    $('#freedomofassembly-additional-registration-fields-editor').prop('hidden', !enabled).toggle(enabled).find('.freedomofassembly-registration-field-row input[name$="[label]"]').prop('required',enabled);
  }
  $(document).on('change', '#freedomofassembly-use-additional-registration-fields', updateAdditionalFieldsEditor);
  $(function () {
    buildNoticeItems(); prepareNoticeSubmission();
    $('#freedomofassembly-registration-fields-list .freedomofassembly-registration-field-row').each(function () { updateOptionsVisibility($(this)); });
    if ($.fn.sortable && $('#freedomofassembly-registration-fields-list').length) { $('#freedomofassembly-registration-fields-list').sortable({ handle: '.freedomofassembly-field-handle', update: reindexFields }); }
    updateAdditionalFieldsEditor();
  });

  // v0.9.6 progressive disclosure and background-mode controls.
  function freedomofassemblyRefreshBackgroundModes(){
    $('.freedomofassembly-background-mode').each(function(){
      var group=$(this).data('group'), mode=$(this).val();
      $('[data-mode-group="'+group+'"]').each(function(){
        var allowed=String($(this).data('mode-show')||'').split(/\s+/);
        $(this).toggle(allowed.indexOf(mode)!==-1);
      });
    });
  }
  $(document).on('change','.freedomofassembly-background-mode',freedomofassemblyRefreshBackgroundModes);
  freedomofassemblyRefreshBackgroundModes();

  $('.freedomofassembly-settings-form > .freedomofassembly-admin-card, .freedomofassembly-email-controls > .freedomofassembly-admin-card').each(function(index){
    var card=$(this), heading=card.children('h2').first();
    if(!heading.length) return;
    var content=card.children().not(heading);
    var defaultState=card.attr('data-default-open'), isOpen=defaultState===undefined?index<2:defaultState==='true';
    var button=$('<button type="button" class="freedomofassembly-card-toggle" aria-expanded="'+(isOpen?'true':'false')+'"></button>');
    button.text(isOpen?'Hide section':'Show section');
    heading.append(button);
    if(!isOpen){ content.hide(); card.addClass('is-collapsed'); }
    button.on('click',function(){
      var expanded=$(this).attr('aria-expanded')==='true';
      $(this).attr('aria-expanded',expanded?'false':'true').text(expanded?'Show section':'Hide section');
      content.stop(true,true).slideToggle(120); card.toggleClass('is-collapsed',expanded);
    });
  });


  // v1.1.9 Invitees-tab collapsible sections. Hiding content does not alter form values.
  $('.freedomofassembly-collapsible-card').each(function(index){
    var card=$(this), heading=card.children('h2').first();
    if(!heading.length || heading.children('.freedomofassembly-card-toggle').length) return;
    var content=card.children().not(heading);
    var isOpen=String(card.attr('data-default-open'))==='true';
    var button=$('<button type="button" class="freedomofassembly-card-toggle"></button>');
    button.attr('aria-expanded',isOpen?'true':'false');
    button.text(isOpen?'Hide section':'Show section');
    heading.append(button);
    if(!isOpen){ content.hide(); card.addClass('is-collapsed'); }
    button.on('click',function(){
      var expanded=$(this).attr('aria-expanded')==='true';
      $(this).attr('aria-expanded',expanded?'false':'true').text(expanded?'Show section':'Hide section');
      content.stop(true,true).slideToggle(120);
      card.toggleClass('is-collapsed',expanded);
    });
  });

  // Documentation deep links: open the destination section without changing its form values.
  function freedomofassemblyOpenGuideDestination() {
    var id = window.location.hash.slice(1);
    if (!/^freedomofassembly-(invitee-status|import-invitees|add-invitee|merge-recipients|record-outlook|bulk-update|pending-nominations|add-event-user|word-documents|invitation-queue|reminder-workflow|reminder-history|add-event|duplicate-event)$/.test(id)) return;
    var target = document.getElementById(id);
    if (!target) return;
    var card = $(target), heading = card.children('h2').first(), toggle = heading.children('.freedomofassembly-card-toggle');
    if (toggle.length && toggle.attr('aria-expanded') === 'false') {
      toggle.attr('aria-expanded', 'true').text('Hide section');
      card.children().not(heading).stop(true,true).show();
      card.removeClass('is-collapsed');
    }
    window.requestAnimationFrame(function(){ target.scrollIntoView({block:'start'}); });
  }
  freedomofassemblyOpenGuideDestination();
  $(window).on('hashchange', freedomofassemblyOpenGuideDestination);
  $(document).on("click",'a[href="#freedomofassembly-add-invitee"],a[href="#freedomofassembly-import-invitees"]',function(){setTimeout(freedomofassemblyOpenGuideDestination,0);});

  // v1.1.10 manual RSVP updates may optionally send an attending confirmation.
  function freedomofassemblyRefreshManualConfirmation(form){
    var status=form.find('.freedomofassembly-manual-rsvp-status').val();
    var option=form.find('.freedomofassembly-manual-confirmation-option');
    var show=status==='attending';
    option.prop('hidden',!show);
    if(!show){ option.find('input[name="send_confirmation"]').prop('checked',false); }
  }
  $('.freedomofassembly-manage-invitee').each(function(){ freedomofassemblyRefreshManualConfirmation($(this)); });
  $(document).on('change','.freedomofassembly-manual-rsvp-status',function(){ freedomofassemblyRefreshManualConfirmation($(this).closest('form')); });

  // Only offer the appropriate optional email for the new guest's response.
  function freedomofassemblyRefreshNewInvitee(form){
    var status=form.find('.freedomofassembly-new-rsvp-status').val();
    [['.freedomofassembly-new-invite-option','no_response'],['.freedomofassembly-new-confirmation-option','attending']].forEach(function(pair){
      var option=form.find(pair[0]), show=status===pair[1];
      option.prop('hidden',!show).toggle(show);
      option.find('input').prop('disabled',!show).prop('checked',false);
    });
  }
  $('.freedomofassembly-add-invitee-form').each(function(){ freedomofassemblyRefreshNewInvitee($(this)); });
  $(document).on('change','.freedomofassembly-new-rsvp-status',function(){ freedomofassemblyRefreshNewInvitee($(this).closest('form')); });

  // Keep release information inside the main FreedomOfAssembly admin content area.
  var releaseFooter=$('.freedomofassembly-release-footer');
  var adminWrap=$('.freedomofassembly-admin-wrap').first();
  if(releaseFooter.length && adminWrap.length){
    releaseFooter.addClass('freedomofassembly-release-footer-in-wrap').appendTo(adminWrap);
  }

})(jQuery);

(function ($) {
  'use strict';
  $(function () {
    $('.freedomofassembly-table-wrap table tbody tr').each(function () {
      var cells = $(this).children('td');
      if (cells.length === 1 && cells.first().attr('colspan')) {
        $(this).addClass('freedomofassembly-empty-row');
      }
    });
  });
})(jQuery);



(function ($) {
  'use strict';
  $(function () {
    var button = $('#freedomofassembly-start-reminder-send');
    if (!button.length || typeof FreedomOfAssemblyEventsReminders === 'undefined') { return; }
    function sendOne(index, token, subject, body) {
      $.post(FreedomOfAssemblyEventsReminders.ajaxUrl, { action: 'freedomofassembly_send_reminder_one', nonce: FreedomOfAssemblyEventsReminders.nonce, token: token, index: index, subject: subject, body: body })
        .done(function (response) {
          var data = response && response.data ? response.data : {};
          if (!response || !response.success) {
            $('.freedomofassembly-reminder-errors').append($('<p>').text(data.message || 'The reminder process stopped.'));
            button.prop('disabled', false);
            return;
          }
          var total = parseInt(data.total, 10) || 1;
          var next = parseInt(data.next, 10) || total;
          var percent = Math.min(100, Math.round((next / total) * 100));
          $('.freedomofassembly-reminder-progress-bar span').css('width', percent + '%');
          $('.freedomofassembly-reminder-progress-text').text(next + ' of ' + total + ' processed — ' + (data.message || ''));
          if (!data.sent) { $('.freedomofassembly-reminder-errors').append($('<p>').text(data.message || 'A reminder was skipped.')); }
          if (next < total) { window.setTimeout(function () { sendOne(next, token, subject, body); }, 850); }
          else { button.text('Reminder Send Complete'); $('.freedomofassembly-reminder-progress-text').append(' Complete.'); }
        })
        .fail(function () { $('.freedomofassembly-reminder-errors').append('<p>The reminder process stopped unexpectedly.</p>'); button.prop('disabled', false); });
    }
    button.on('click', function () {
      var token = String(button.data('token') || '');
      var subject = $('#freedomofassembly-reminder-subject').val() || '';
      var body = $('#freedomofassembly-reminder-body').val() || '';
      if (!subject.trim() || !body.trim()) { window.alert('Enter a reminder subject and body.'); return; }
      if (!window.confirm('Send the reminder to the selected recipients now?')) { return; }
      button.prop('disabled', true);
      $('#freedomofassembly-reminder-progress').prop('hidden', false);
      $('.freedomofassembly-reminder-errors').empty();
      sendOne(0, token, subject, body);
    });
  });
})(jQuery);

(function ($) {
  'use strict';
  $(function () {
    var mode = $('select[name="guest_referral_mode"]');
    var enabled = $('input[name="referral_reason_enabled"]');
    var required = $('input[name="referral_reason_required"]');
    if (!mode.length || !enabled.length || !required.length) { return; }
    mode.on('change', function () {
      var value = String(mode.val() || 'neither');
      if (value === 'nominate') {
        enabled.prop('checked', true);
        required.prop('checked', true);
      } else if (value === 'invite') {
        enabled.prop('checked', true);
        required.prop('checked', false);
      }
    });
  });
})(jQuery);


/* v1.2.08 contextual help across FreedomOfAssembly admin screens */
(function(){
  'use strict';
  var help = {
    'Reusable event tokens':'Insert these placeholders into compatible event copy. They are replaced with the current event values when displayed.',
    'Event name and slug':'The title identifies the event. The slug controls the event-page URL and should normally remain stable after invitations are sent.',
    'Event Coordinators':'Assign Coordinators to this event. Coordinators can manage attendee activity only for events to which they are assigned; Event Admins retain access to all events.',
    'Date and time':'Controls the event schedule and timezone used on the page, in emails and in calendar links.',
    'Location':'Controls the venue details shown for this event. Review public display and map/link behavior before publishing.',
    'Design colors':'Sets event-page colors. Response text and referral content inherit the response-area color settings unless separately configured.',
    'Page typography':'Controls heading and body typography for the public event page.',
    'Hero and branding':'Controls the event hero, logo/brand presentation and associated imagery.',
    'Event details copy':'Edit the public event description and details-area headings. Keep H1 reserved for the event title.',
    'Response access and purpose':'Controls who may submit a response and what the response form is intended to collect.',
    'Response section copy and styling':'Controls the wording, colors and supporting text around the RSVP/response area.',
    'Attendee referrals':'Choose whether verified invitees may nominate someone, directly invite someone, or have no referral option. Direct invites remain subject to event capacity.',
    'Notices':'Display informational event notices without collecting an attendee response.',
    'Additional registration fields':'Add event-specific response fields only when reasonably necessary. Saving new or materially changed fields may require compliance confirmation.',
    'Configured fields':'Review, edit and reorder the additional response fields already configured for this event.',
    'Configured fields':'Review, edit and reorder the additional fields already configured for this event.',
    'Registration availability':'Controls whether the event is accepting responses. Closing registration does not remove existing invitees or responses.',
    'Internal response notification':'Controls internal notifications generated by attendee responses; it does not replace attendee confirmation emails.',
    'Optional content below the response section':'Add public content that appears after the response area.',
    'Public messages':'Customize messages attendees see for conditions such as closed registration or invalid access.',
    'Add Event User':'Add a new WordPress Subscriber or assign FreedomOfAssembly access to an existing WordPress user who does not already have an Event role. Existing WordPress roles are preserved.',
    'Current FreedomOfAssembly users':'Manage Event access within your permitted hierarchy. Coordinators may add Coordinators but may manage or remove Contributors only.',
    'Bulk add FreedomOfAssembly users':'Add multiple Event users at once. Existing WordPress roles are preserved and existing FreedomOfAssembly assignments are not overwritten.',
    'FreedomOfAssembly access':'FreedomOfAssembly permissions are separate from WordPress roles. A user can remain a WordPress Subscriber while receiving event-specific access.',
    'Event contacts':'Shows the Coordinator and Event Admin contacts for this event. Contributors should contact them when a change requires higher access.',
    'Invitation batch queue':'Shows WordPress invitation email activity. Sending limits and connector configuration still apply.',
    'Outlook mail-merge documents':'Download Word-formatted invitation or reminder content for approved Outlook mail-merge workflows.',
    'Manual reminder workflow':'Use this area for deliberate reminder sends or exports; reminders are not automatically scheduled.',
    'Reminder history':'Shows previously recorded reminder activity for this event.',
    'Reusable email tokens':'Insert event or attendee placeholders into compatible email-template fields.',
    'Invitation email':'Controls the standard WordPress invitation sent from FreedomOfAssembly.',
    'Attending confirmation email':'Controls the confirmation sent after a positive RSVP when confirmation sending is enabled.',
    'Reminder email':'Controls the standard reminder content used for manual reminder activity.',
    'Delivery and replies':'Controls sender/reply behavior. Mail delivery also depends on the configured WordPress mail connector.',
    'WordPress mail connector':'Shows or controls the mail connection used by WordPress. Connector availability and sending limits may depend on the mail provider.',
    'Internal notifications':'Controls administrative email notifications; recipient access and event assignments still govern what recipients can do in the tool.',
    'Suppressed addresses':'Addresses on this list should not receive event email from the tool until suppression is removed.',
    'Add an address':'Manually suppress an email address and optionally record why.',
    'Legal links':'Controls centrally managed legal/privacy links used across events.',
    'External email disclaimer':'Controls disclaimer content used in applicable event emails.',
    'Global unsubscribe':'Controls global unsubscribe behavior across FreedomOfAssembly email.',
    'Available presets':'Apply saved event defaults carefully; presets can change multiple settings at once.',
    'Create preset from an event':'Save reusable settings from an existing event for future event creation.',
    'How preset changes work':'Explains which settings a preset changes and which event-specific information is preserved.',
    'Add New Event':'Create a new event using the selected defaults or preset. Review all event-specific details before publishing.',
    'Duplicate Current Event':'Create a new event based on the current event while keeping attendee data separate.',
    'Permanently purge attendee data':'Removes attendee data from the selected event. This is intentionally restricted and should be used only when appropriate.',
    'Permanently delete event':'Permanently removes the selected event subject to the plugin safeguards.',
    'Internal response notification':'Controls who receives internal RSVP notifications for this event.',
    'Send test email':'Send a test using the current template/settings before using them for attendees.',
    'Review and send':'Review recipients and message details before initiating an email action.',
    'Selected recipients':'Shows the invitees selected for the current email workflow.',
    'Import preview':'Review parsed records and any warnings before committing an import.',
    'Confirm permitted registration information':'Compliance confirmation is required before certain registration-field changes can be saved.'
  };
  function textOfHeading(el){
    var clone=el.cloneNode(true);
    Array.prototype.forEach.call(clone.querySelectorAll('button,.freedomofassembly-help-tip'),function(n){n.remove();});
    return (clone.textContent||'').replace(/\\s+/g,' ').trim();
  }
  function fallback(title){
    return 'Help for '+title+'. Available actions may vary by FreedomOfAssembly role, assigned event and the current event configuration.';
  }
  function addTip(heading){
    if(!heading || heading.querySelector('.freedomofassembly-help-tip')) return;
    var title=textOfHeading(heading);
    if(!title) return;
    var tip=document.createElement('button');
    tip.type='button';
    tip.className='freedomofassembly-help-tip';
    tip.setAttribute('aria-label','Help: '+title);
    tip.setAttribute('data-tooltip',help[title]||fallback(title));
    tip.textContent='?';
    tip.addEventListener('click',function(e){
      e.preventDefault();e.stopPropagation();
      document.querySelectorAll('.freedomofassembly-help-tip.is-open').forEach(function(other){if(other!==tip) other.classList.remove('is-open');});
      tip.classList.toggle('is-open');
    });
    heading.appendChild(tip);
  }
  function init(){
    document.querySelectorAll('.freedomofassembly-admin-wrap .freedomofassembly-admin-card > h2, .freedomofassembly-admin-wrap .freedomofassembly-admin-card > h3, .freedomofassembly-admin-wrap .freedomofassembly-fields-toolbar > h4').forEach(addTip);
    document.addEventListener('click',function(e){if(!e.target.closest('.freedomofassembly-help-tip')) document.querySelectorAll('.freedomofassembly-help-tip.is-open').forEach(function(t){t.classList.remove('is-open');});});
    document.addEventListener('keydown',function(e){if(e.key==='Escape') document.querySelectorAll('.freedomofassembly-help-tip.is-open').forEach(function(t){t.classList.remove('is-open');});});
  }
  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',init); else init();
})();

/* 1.4.1 admin-only table controls. No guest data is stored in preferences. */
(function () {
  'use strict';
  function init() {
    document.querySelectorAll('.freedomofassembly-admin-wrap .freedomofassembly-table-wrap').forEach(function (wrap) {
      var table = wrap.querySelector('table');
      if (!table) return;
      var bar = document.createElement('div'), spacer = document.createElement('div');
      bar.className = 'freedomofassembly-top-scroll'; bar.tabIndex = 0;
      bar.setAttribute('role', 'region'); bar.setAttribute('aria-label', 'Scroll table horizontally');
      bar.appendChild(spacer); wrap.parentNode.insertBefore(bar, wrap);
      function syncSize() { spacer.style.width = table.scrollWidth + 'px'; bar.hidden = wrap.scrollWidth <= wrap.clientWidth + 1 || !wrap.clientWidth; }
      bar.addEventListener('scroll', function () { if (wrap.scrollLeft !== bar.scrollLeft) wrap.scrollLeft = bar.scrollLeft; });
      wrap.addEventListener('scroll', function () { if (bar.scrollLeft !== wrap.scrollLeft) bar.scrollLeft = wrap.scrollLeft; });
      if (window.ResizeObserver) { var observer = new ResizeObserver(syncSize); observer.observe(wrap); observer.observe(table); }
      window.addEventListener('resize', syncSize); syncSize();
    });
    var tools = document.querySelector('.freedomofassembly-invitee-display-tools'), table = document.querySelector('.freedomofassembly-invitees-table');
    if (!tools || !table) return;
    var key = 'freedomofassembly.admin.141.' + tools.dataset.user, prefs = {};
    try { prefs = JSON.parse(localStorage.getItem(key) || '{}') || {}; } catch (e) {}
    function save() { try { localStorage.setItem(key, JSON.stringify(prefs)); } catch(e) {} }
    var size = document.querySelector('.freedomofassembly-page-size'), url = new URL(location.href);
    if (size) {
      if (url.searchParams.has('freedomofassembly_rows')) { prefs.rows = size.value; save(); }
      else if (['25','50','100','250','1000'].indexOf(String(prefs.rows)) !== -1 && size.value !== String(prefs.rows)) {
        url.searchParams.set('freedomofassembly_rows', String(prefs.rows)); url.searchParams.delete('freedomofassembly_list_page'); location.replace(url.href); return;
      }
    }
    var compactLabel = document.createElement('label'), compact = document.createElement('input');
    compact.type = 'checkbox'; compact.checked = prefs.compact === true;
    compactLabel.append(compact, document.createTextNode(' Compact view')); tools.appendChild(compactLabel);
    function applyCompact() { table.classList.toggle('freedomofassembly-compact', compact.checked); }
    compact.addEventListener('change', function () { prefs.compact = compact.checked; save(); applyCompact(); }); applyCompact();
    var options = document.createElement('details'), summary = document.createElement('summary');
    options.className = 'freedomofassembly-column-options'; summary.textContent = 'Columns'; options.appendChild(summary);
    var hidden = Array.isArray(prefs.hidden) ? prefs.hidden.filter(function(n){return [3,4,5,6,7,8,9,10].indexOf(n)!==-1;}) : [];
    var checks = [];
    function applyColumns() {
      Array.from(table.rows).forEach(function(row){ if(row.cells.length !== 12) return; Array.from(row.cells).forEach(function(cell,i){ cell.hidden = hidden.indexOf(i)!==-1; }); });
      var visible = 12-hidden.length; table.style.minWidth = Math.max(900,1450-hidden.length*100)+'px';
      var empty = table.querySelector('tbody td[colspan]'); if(empty) empty.colSpan=visible;
      prefs.hidden = hidden; save(); window.dispatchEvent(new Event('resize'));
    }
    [3,4,5,6,7,8,9,10].forEach(function(i){
      var label=document.createElement('label'), check=document.createElement('input'); check.type='checkbox'; check.checked=hidden.indexOf(i)===-1;
      label.append(check,document.createTextNode(' '+table.tHead.rows[0].cells[i].textContent.replace(/[▲▼]/g,'').trim())); options.appendChild(label); checks.push(check);
      check.addEventListener('change',function(){ hidden=hidden.filter(function(n){return n!==i;}); if(!check.checked)hidden.push(i); applyColumns(); });
    });
    var reset=document.createElement('button');reset.type='button';reset.className='button';reset.textContent='Show all columns';reset.addEventListener('click',function(){hidden=[];checks.forEach(function(c){c.checked=true;});applyColumns();}); options.appendChild(reset);tools.appendChild(options);
    tools.hidden=false;applyColumns();
    // Filtering remains a normal authorized GET request; indicate navigation without changing POST handlers.
    var filter=document.querySelector('.freedomofassembly-invitee-status-section form.freedomofassembly-filter-bar[method="get"]');
    if(filter){filter.addEventListener('submit',function(){filter.setAttribute('aria-busy','true');var msg=document.createElement('span');msg.setAttribute('role','status');msg.textContent=' Loading invitees…';filter.appendChild(msg);});}
    window.addEventListener('pageshow',function(){if(filter){filter.removeAttribute('aria-busy');filter.querySelectorAll('[role="status"]').forEach(function(n){n.remove();});}});
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
