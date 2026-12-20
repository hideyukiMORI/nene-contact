import { describe, expect, it } from 'vitest';
import {
  defaultAppearance,
  toContactForm,
  toContactFormDetail,
  toContactFormDraft,
  toContactFormList,
  toCreateContactFormDto,
} from '@/entities/contact-form/mapper';

describe('contact-form mappers', () => {
  it('preserves the 50 MB file policy across a builder edit', () => {
    const config = {
      fmt_image: true,
      fmt_pdf: true,
      fmt_doc: true,
      max_size: 50,
      multiple: true,
      max_count: 5,
    };
    const field = { field_type: 'file' as const, name: 'file', label: { ja: '資料' }, config };
    const draft = toContactFormDraft({
      id: 1,
      name: 'Contact',
      public_form_key: 'sample',
      default_locale: 'ja',
      locales: ['ja'],
      status: 'active',
      consent_required: false,
      fields: [field],
    });
    expect(toCreateContactFormDto(draft).fields[0]).toMatchObject({ config });
  });

  it('maps a contact form DTO to the model', () => {
    const model = toContactForm({
      id: 3,
      name: 'Contact us',
      public_form_key: 'abc',
      default_locale: 'ja',
      locales: ['ja', 'en'],
      status: 'active',
      consent_required: true,
      fields: [],
    });

    expect(model).toEqual({
      id: 3,
      name: 'Contact us',
      publicFormKey: 'abc',
      defaultLocale: 'ja',
      locales: ['ja', 'en'],
      status: 'active',
      consentRequired: true,
    });
  });

  it('defaults a missing list to empty', () => {
    expect(toContactFormList({})).toEqual({ items: [], total: 0 });
  });

  it('maps a draft to the create request, omitting empty optionals', () => {
    const dto = toCreateContactFormDto({
      name: 'Contact us',
      description: '',
      publicFormKey: '',
      defaultLocale: 'ja',
      locales: ['ja'],
      allowedOrigins: ['https://example.com'],
      consentRequired: false,
      consentLabel: null,
      retentionDays: null,
      appearance: defaultAppearance(),
      submitLabel: null,
      postSubmit: 'message',
      successMessage: null,
      redirectUrl: null,
      adminNotificationSubject: null,
      adminNotificationBody: null,
      fields: [
        {
          id: 'f1',
          fieldType: 'email',
          name: 'email',
          label: { ja: 'メール' },
          description: '',
          placeholder: '',
          required: true,
          options: null,
        },
      ],
    });

    expect(dto).toEqual({
      name: 'Contact us',
      default_locale: 'ja',
      locales: ['ja'],
      allowed_origins: ['https://example.com'],
      consent_required: false,
      appearance: defaultAppearance(),
      post_submit: 'message',
      fields: [{ field_type: 'email', name: 'email', label: { ja: 'メール' }, required: true }],
    });
    expect(dto).not.toHaveProperty('consent_label');
    expect(dto).not.toHaveProperty('retention_days');
    expect(dto).not.toHaveProperty('submit_label');
    expect(dto).not.toHaveProperty('redirect_url');
  });

  it('reads appearance from the DTO (defaults when absent) and re-serializes it', () => {
    const withDefaults = toContactFormDraft({
      id: 1,
      name: 'A',
      public_form_key: 'a',
      default_locale: 'ja',
      locales: ['ja'],
      status: 'active',
      consent_required: false,
      fields: [],
    });
    expect(withDefaults.appearance).toEqual(defaultAppearance());

    const custom = toContactFormDraft({
      id: 1,
      name: 'A',
      public_form_key: 'a',
      default_locale: 'ja',
      locales: ['ja'],
      status: 'active',
      consent_required: false,
      appearance: {
        mode: 'inline',
        colors: { accent: '#e11d48' },
        radius: { input: 16 },
        hero: { on: false },
      },
      fields: [],
    });
    expect(custom.appearance.mode).toBe('inline');
    expect(custom.appearance.colors.accent).toBe('#e11d48');
    expect(custom.appearance.radius.input).toBe(16);
    expect(custom.appearance.hero.on).toBe(false);
    // Untouched leaves keep defaults (deep merge).
    expect(custom.appearance.colors.surface).toBe('#ffffff');
    expect(custom.appearance.radius.form).toBe(14);

    expect(toCreateContactFormDto(custom).appearance).toEqual(custom.appearance);
  });

  it('maps a form DTO to an editable draft (and survives a round-trip to the request)', () => {
    const draft = toContactFormDraft({
      id: 9,
      name: 'Contact us',
      public_form_key: 'abc',
      default_locale: 'ja',
      locales: ['ja', 'en'],
      allowed_origins: ['https://example.com'],
      status: 'active',
      consent_required: true,
      consent_label: { ja: '同意します' },
      retention_days: 30,
      submit_label: { ja: '送信する' },
      post_submit: 'redirect',
      redirect_url: 'https://example.com/thanks',
      fields: [
        {
          id: 4,
          field_type: 'select',
          name: 'topic',
          label: { ja: '種別' },
          required: true,
          options: [{ value: 'a', label: { ja: 'A' } }],
          sort_order: 0,
        },
      ],
    });

    expect(draft.name).toBe('Contact us');
    expect(draft.allowedOrigins).toEqual(['https://example.com']);
    expect(draft.consentLabel).toEqual({ ja: '同意します' });
    expect(draft.retentionDays).toBe(30);
    expect(draft.submitLabel).toEqual({ ja: '送信する' });
    expect(draft.postSubmit).toBe('redirect');
    expect(draft.redirectUrl).toBe('https://example.com/thanks');
    expect(draft.fields).toHaveLength(1);
    expect(draft.fields[0]?.id).toBe('4');
    expect(draft.fields[0]?.options).toEqual([{ value: 'a', label: { ja: 'A' } }]);

    // A select field carries a default choice config (builder spec v2.0).
    expect(draft.fields[0]?.choice?.style).toBe('radio');

    // The draft re-serializes to the request shape used for the PUT, including the choice config.
    const dto = toCreateContactFormDto(draft);
    expect(dto.name).toBe('Contact us');
    expect(dto.submit_label).toEqual({ ja: '送信する' });
    expect(dto.post_submit).toBe('redirect');
    expect(dto.redirect_url).toBe('https://example.com/thanks');
    expect(dto.fields[0]).toEqual({
      field_type: 'select',
      name: 'topic',
      label: { ja: '種別' },
      required: true,
      options: [{ value: 'a', label: { ja: 'A' } }],
      config: {
        style: 'radio',
        defaults: [],
        other: false,
        other_config: {
          label: 'その他',
          placeholder: '具体的にご記入ください',
          required: false,
          max_len: 0,
        },
        count_rule: { min_on: false, min: 1, max_on: false, max: 3 },
        image: { enabled: false, layout: 'card', cols: 2, ratio: '1:1' },
      },
    });
  });

  it('maps a form DTO to the full detail (draft + server identity)', () => {
    const detail = toContactFormDetail({
      id: 9,
      name: 'Contact us',
      public_form_key: 'abc',
      default_locale: 'ja',
      locales: ['ja'],
      allowed_origins: [],
      status: 'disabled',
      consent_required: false,
      fields: [],
    });

    expect(detail.id).toBe(9);
    expect(detail.publicFormKey).toBe('abc');
    expect(detail.status).toBe('disabled');
    // and it still carries the editable draft fields
    expect(detail.name).toBe('Contact us');
    expect(detail.fields).toEqual([]);
  });
});
