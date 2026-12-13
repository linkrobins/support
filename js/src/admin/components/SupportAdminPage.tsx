import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import Form from 'flarum/common/components/Form';
import FormSectionGroup from 'flarum/admin/components/FormSectionGroup';
import FormSection from 'flarum/admin/components/FormSection';
import extractText from 'flarum/common/utils/extractText';
import CategoryEditorModal from './CategoryEditorModal';
import SavedReplyEditorModal from './SavedReplyEditorModal';
import AppealBannedUsersModal from './AppealBannedUsersModal';
import { loadCategoriesList } from '../utils';

/** Chat providers, by setting value, with the name shown in the admin. */
const PROVIDERS: Record<string, string> = {
  anthropic: 'Anthropic',
  openai: 'OpenAI',
  gemini: 'Google Gemini',
  compatible: 'OpenAI-compatible',
};

export default class SupportAdminPage extends ExtensionPage {
  categories: any[] = [];
  loadingCats = true;
  catError: any = null;
  savedReplies: any[] = [];
  loadingReplies = true;

  oninit(vnode: any) {
    super.oninit(vnode);
    this.categories = [];
    this.loadingCats = true;
    this.catError = null;
    this._loadCategories();
    this._loadSavedReplies();
  }

  _loadSavedReplies() {
    this.loadingReplies = true;
    app.store
      .find('linkrobins-support-saved-replies', { page: { limit: 200 } })
      .then((replies: any) => {
        this.savedReplies = replies || [];
        this.loadingReplies = false;
        m.redraw();
      })
      .catch(() => {
        this.loadingReplies = false;
        m.redraw();
      });
  }

  _renderSavedRepliesSection() {
    const open = (reply: any) => app.modal.show(SavedReplyEditorModal, { reply, onSaved: () => this._loadSavedReplies() });

    return [
      <p className="helpText">{app.translator.trans('linkrobins-support.admin.saved_replies.intro')}</p>,
      this.loadingReplies ? (
        <LoadingIndicator />
      ) : this.savedReplies.length === 0 ? (
        <div className="LinkRobinsSupportAdmin-empty">{app.translator.trans('linkrobins-support.admin.saved_replies.empty')}</div>
      ) : (
        <div className="LinkRobinsSupportAdmin-tableWrap">
          <table className="LinkRobinsSupportAdmin-catTable">
            <tbody>
              {this.savedReplies.map((r: any) => (
                <tr key={'saved-' + r.id()}>
                  <td>
                    <strong>{r.title()}</strong>
                  </td>
                  <td className="LinkRobinsSupportAdmin-savedPreview">
                    {(r.content() || '').slice(0, 90) + ((r.content() || '').length > 90 ? '…' : '')}
                  </td>
                  <td className="LinkRobinsSupportAdmin-actions">
                    <Button className="Button" icon="fas fa-pencil-alt" onclick={() => open(r)}>
                      {app.translator.trans('linkrobins-support.admin.saved_replies.edit_button')}
                    </Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ),
      <Button className="Button" icon="fas fa-plus" onclick={() => open(null)}>
        {app.translator.trans('linkrobins-support.admin.saved_replies.new_button')}
      </Button>,
    ];
  }

  _loadCategories() {
    this.loadingCats = true;
    m.redraw();
    loadCategoriesList()
      .then((cats: any[]) => {
        this.categories = cats || [];
        this.loadingCats = false;
        m.redraw();
      })
      .catch((err: any) => {
        this.catError = err;
        this.loadingCats = false;
        console.error('[linkrobins/support] categories load failed:', err);
        m.redraw();
      });
  }

  // Render the page using Flarum's standard ExtensionPage scaffolding: a
  // FormSectionGroup of stacked, labelled FormSections -- the same layout the
  // core Tags extension admin page uses.
  content() {
    return (
      <div className="ExtensionPage-settings LinkRobinsSupportAdmin">
        <div className="container">
          <FormSectionGroup>
            <FormSection label={app.translator.trans('linkrobins-support.admin.categories.heading')}>{this._renderCategoriesSection()}</FormSection>
            <FormSection label={app.translator.trans('linkrobins-support.admin.saved_replies.heading')}>
              {this._renderSavedRepliesSection()}
            </FormSection>
            <FormSection label={app.translator.trans('linkrobins-support.admin.chat.heading')}>{this.chatSettings()}</FormSection>
            <FormSection label={app.translator.trans('linkrobins-support.admin.navigation.heading')}>{this._renderNavigationSection()}</FormSection>
            <FormSection label={app.translator.trans('linkrobins-support.admin.auto_close.heading')}>{this._renderAutoCloseSection()}</FormSection>
            <FormSection label={app.translator.trans('linkrobins-support.admin.rate_limits.heading')}>{this._renderSettingsSection()}</FormSection>
            <FormSection label={app.translator.trans('linkrobins-support.admin.appeal_bans.heading_alt')}>
              {this._renderAppealBansSection()}
            </FormSection>
          </FormSectionGroup>
        </div>
      </div>
    );
  }

  private chatKey = '';
  private savingKey = false;

  private chatSettings() {
    const label = (key: string) => app.translator.trans('linkrobins-support.admin.chat.' + key);
    const field = (key: string, type = 'boolean', extra: any = {}) =>
      this.buildSettingComponent({
        setting: 'linkrobins-support.chat_' + key,
        type,
        label: label(key),
        ...extra,
      });
    const provider = 'linkrobins-support.chat_provider';
    const current = this.setting(provider, 'anthropic')();
    const anthropic = current === 'anthropic';
    const settings = app.data.settings as Record<string, string>;
    const keyState = settings['linkrobins-support.chat_key_state_' + current] || '';
    const missing = (settings['linkrobins-support.chat_missing'] || '').split(',').filter(Boolean);
    const aiOn = !!Number(this.setting('linkrobins-support.chat_ai')());

    return (
      <div>
        {field('enabled')}
        {field('guests')}
        <p className="helpText">{label('guests_help')}</p>
        {field('disable_wiki')}
        {field('tags', 'text')}
        <p className="helpText">{label('sources_help')}</p>
        {field('ai')}
        <p className="helpText">{label('privacy')}</p>
        {aiOn && missing.length ? (
          <div className="Alert Alert--warning LinkRobinsSupportAdmin-chatNotice">
            {app.translator.trans('linkrobins-support.admin.chat.missing', {
              items: missing.map((m) => extractText(label('missing_' + m))).join(', '),
            })}
          </div>
        ) : null}
        <div className="Form-group">
          <label for="chat-provider">{label('provider')}</label>
          {/* Core's Select markup: FormControl hides the browser's arrow, the caret puts one back. */}
          <span className="Select">
            <select
              id="chat-provider"
              className="Select-input FormControl"
              value={current}
              onchange={(e: Event) => {
                this.chatKey = '';
                this.setting(provider)((e.target as HTMLSelectElement).value);
              }}
            >
              {Object.keys(PROVIDERS).map((value) => (
                <option value={value}>{PROVIDERS[value]}</option>
              ))}
            </select>
            <Icon name="fas fa-sort" className="Select-caret" />
          </span>
        </div>
        {/* The key sits with the provider it belongs to, and saves on its own:
            it goes to its own endpoint, never through Save Changes. */}
        <div className="Form-group LinkRobinsSupportAdmin-key">
          <label for="support-provider-key">
            {app.translator.trans('linkrobins-support.admin.chat.key', { provider: PROVIDERS[current] || current })}
          </label>
          <p className="helpText LinkRobinsSupportAdmin-keyState">
            {keyState === 'env' ? label('key_state_env') : keyState === 'stored' ? label('key_state_stored') : label('key_state_none')}
          </p>
          <div className="LinkRobinsSupportAdmin-keyRow">
            <input
              id="support-provider-key"
              className="FormControl"
              type="password"
              autocomplete="new-password"
              value={this.chatKey}
              oninput={(event: Event) => {
                this.chatKey = (event.target as HTMLInputElement).value;
              }}
            />
            <Button type="button" className="Button" disabled={this.savingKey || !this.chatKey.trim()} onclick={() => this.saveKey(current, false)}>
              {label('save_key')}
            </Button>
            {keyState === 'stored' ? (
              <Button
                type="button"
                className="Button Button--link"
                disabled={this.savingKey}
                onclick={() => {
                  if (window.confirm(extractText(label('confirm')))) this.saveKey(current, true);
                }}
              >
                {label('remove_key')}
              </Button>
            ) : null}
          </div>
          <p className="helpText">{label('key_help')}</p>
        </div>
        {field('model', 'text')}
        {anthropic
          ? field('effort', 'select', {
              options: {
                '': extractText(label('effort_none')),
                low: extractText(label('effort_low')),
                medium: extractText(label('effort_medium')),
                high: extractText(label('effort_high')),
              },
              default: '',
              help: label('effort_help'),
            })
          : null}
        {anthropic ? field('us_only', 'boolean', { help: label('us_only_help') }) : null}
        {field('instructions', 'textarea')}
        {field('input_price', 'text')}
        {field('output_price', 'text')}
        <p className="helpText">{label('prices_help')}</p>
        {field('ai_budget_usd', 'text')}
        {field('ai_visitor_daily_usd', 'text')}
        <h4>{label('sensitive_heading')}</h4>
        <p className="helpText">{label('sensitive_help')}</p>
        {['payments', 'security', 'account'].map((group) =>
          this.buildSettingComponent({
            setting: 'linkrobins-support.chat_sensitive_' + group,
            type: 'boolean',
            label: label('sensitive_' + group),
            help: label('sensitive_' + group + '_help'),
            default: '1',
          })
        )}
        {field('sensitive_extra', 'textarea', { help: label('sensitive_extra_help') })}
        <div className="Form-group Form-controls">{this.submitButton()}</div>
      </div>
    );
  }

  onsaved() {
    super.onsaved();
    // The model, provider and prices may have changed what the chat still lacks.
    this.refreshChatStatus();
  }

  /**
   * Re-read the key states and what the chat's AI still lacks. The page load
   * computes them once; without this the "still missing" notice keeps
   * listing what was just saved until a reload.
   */
  private refreshChatStatus() {
    app
      .request<{ keyStates: Record<string, string>; missing: string[] }>({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + '/linkrobins-support-chat-status',
        errorHandler: () => {},
      })
      .then((status) => {
        const settings = app.data.settings as Record<string, string>;
        Object.entries(status.keyStates || {}).forEach(([provider, state]) => {
          settings['linkrobins-support.chat_key_state_' + provider] = state;
        });
        settings['linkrobins-support.chat_missing'] = (status.missing || []).join(',');
        m.redraw();
      })
      .catch(() => {
        // Keep what the page loaded with; a reload shows the current state.
      });
  }

  private async saveKey(provider: string, remove: boolean) {
    this.savingKey = true;
    try {
      await app.request({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/linkrobins-support-chat-key',
        body: { provider, key: remove ? '' : this.chatKey, remove },
        errorHandler: () => {},
      });
      // Only a marker is ever held here, never the key. An environment key keeps winning after a removal.
      const settings = app.data.settings as Record<string, string>;
      const stateKey = 'linkrobins-support.chat_key_state_' + provider;
      if (settings[stateKey] !== 'env') settings[stateKey] = remove ? '' : 'stored';
      app.alerts.show({ type: 'success' }, app.translator.trans('linkrobins-support.admin.chat.saved'));
      this.refreshChatStatus();
    } catch {
      app.alerts.show({ type: 'error' }, app.translator.trans('linkrobins-support.admin.chat.failed'));
    } finally {
      this.savingKey = false;
      this.chatKey = '';
      m.redraw();
    }
  }

  _renderCategoriesSection() {
    return [
      <p className="helpText">{app.translator.trans('linkrobins-support.admin.categories.intro')}</p>,
      this.catError ? <div className="Alert Alert--danger">{app.translator.trans('linkrobins-support.admin.category_editor.error_load')}</div> : null,
      this.loadingCats ? (
        <LoadingIndicator />
      ) : this.categories.length === 0 ? (
        <div className="LinkRobinsSupportAdmin-empty">{app.translator.trans('linkrobins-support.admin.categories.empty')}</div>
      ) : (
        <div className="LinkRobinsSupportAdmin-tableWrap">
          <table className="LinkRobinsSupportAdmin-catTable">
            <thead>
              <tr>
                <th>{app.translator.trans('linkrobins-support.admin.categories.column_name')}</th>
                <th>{app.translator.trans('linkrobins-support.admin.categories.column_type')}</th>
                <th>{app.translator.trans('linkrobins-support.admin.categories.column_assignee')}</th>
                <th>{app.translator.trans('linkrobins-support.admin.categories.column_tickets')}</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {this.categories.map((c: any) => (
                <tr key={'cat-' + c.id()}>
                  <td>
                    {c.icon() ? <Icon name={c.icon()} style={c.color() ? { color: c.color() } : undefined} /> : null} <strong>{c.name()}</strong>
                  </td>
                  <td>{this._typeLabel(c)}</td>
                  <td>{this._assigneeLabel(c)}</td>
                  <td>{c.ticketCount() || 0}</td>
                  <td className="LinkRobinsSupportAdmin-actions">
                    <Button
                      className="Button"
                      icon="fas fa-pencil-alt"
                      title={extractText(app.translator.trans('linkrobins-support.admin.categories.edit_button'))}
                      onclick={() => this._openEditor(c)}
                    >
                      {app.translator.trans('linkrobins-support.admin.categories.edit_button')}
                    </Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ),
      <Button className="Button" icon="fas fa-plus" onclick={() => this._openEditor(null)}>
        {app.translator.trans('linkrobins-support.admin.categories.new_button')}
      </Button>,
    ];
  }

  /**
   * Who a category routes to, or a muted "all staff" / "silent" when it routes to nobody
   * -- an empty cell would read as missing data rather than as the default.
   */
  _assigneeLabel(category: any) {
    if (category.isSilent && category.isSilent()) {
      return (
        <span className="LinkRobinsSupportAdmin-noAssignee">
          <i className="fas fa-bell-slash" style={{ marginInlineEnd: '4px' }} />
          {app.translator.trans('linkrobins-support.admin.categories.assignee_silent')}
        </span>
      );
    }
    const group = category.defaultAssignedGroup && category.defaultAssignedGroup();
    if (group) {
      const gName = group.namePlural() || group.nameSingular() || '#' + group.id();
      return (
        <span>
          <i className="fas fa-users" style={{ marginInlineEnd: '4px' }} />
          {gName}
        </span>
      );
    }
    const user = category.defaultAssignee && category.defaultAssignee();
    if (!user) {
      return (
        <span className="LinkRobinsSupportAdmin-noAssignee">{app.translator.trans('linkrobins-support.admin.categories.assignee_all_staff')}</span>
      );
    }
    return (
      <span>
        <i className="fas fa-user" style={{ marginInlineEnd: '4px' }} />
        {user.displayName() || user.username()}
      </span>
    );
  }

  _typeLabel(category: any) {
    const typeId = (category.ticketType && category.ticketType()) || 'standard';
    const types = (app.forum && app.forum.attribute<any[]>('supportTicketTypes')) || [];
    const matched = types.find((t: any) => t.id === typeId);
    if (matched && matched.name) {
      return <span className="badge">{matched.name}</span>;
    }
    return (
      <span className="badge">
        {typeId === 'appeal'
          ? app.translator.trans('linkrobins-support.admin.categories.appeal_badge')
          : app.translator.trans('linkrobins-support.admin.categories.general_badge')}
      </span>
    );
  }

  _openEditor(category: any) {
    if (!app.modal) return;
    app.modal.show(CategoryEditorModal, {
      category,
      onSaved: () => {
        this._loadCategories();
      },
    });
  }

  // --- Settings section ---

  _renderNavigationSection() {
    const settings = [
      {
        setting: 'linkrobins-support.nav_in_sidebar',
        labelKey: 'linkrobins-support.admin.navigation.in_sidebar',
        helpKey: 'linkrobins-support.admin.navigation.in_sidebar_help',
        default: '1',
      },
      {
        setting: 'linkrobins-support.nav_in_account_menu',
        labelKey: 'linkrobins-support.admin.navigation.in_account_menu',
        helpKey: 'linkrobins-support.admin.navigation.in_account_menu_help',
        default: '1',
      },
      {
        setting: 'linkrobins-support.forum_nav_on_support_pages',
        labelKey: 'linkrobins-support.admin.navigation.forum_nav',
        helpKey: 'linkrobins-support.admin.navigation.forum_nav_help',
        default: '0',
      },
    ];

    return (
      <Form>
        <p className="helpText">{app.translator.trans('linkrobins-support.admin.navigation.intro')}</p>
        {settings.map((s) =>
          this.buildSettingComponent({
            setting: s.setting,
            label: app.translator.trans(s.labelKey),
            help: app.translator.trans(s.helpKey),
            type: 'bool',
            default: s.default,
          })
        )}
        <div className="Form-group Form-controls">{this.submitButton()}</div>
      </Form>
    );
  }

  _renderSettingsSection() {
    const fields = [
      {
        key: 'linkrobins-support.appeal_limit_per_window',
        labelKey: 'linkrobins-support.admin.rate_limits.max_appeals_per_window',
        helpKey: 'linkrobins-support.admin.rate_limits.max_appeals_per_window_help',
        min: 1,
        defaultValue: '3',
      },
      {
        key: 'linkrobins-support.appeal_window_days',
        labelKey: 'linkrobins-support.admin.rate_limits.appeal_window_days',
        helpKey: 'linkrobins-support.admin.rate_limits.appeal_window_days_help',
        min: 1,
        defaultValue: '30',
      },
      {
        key: 'linkrobins-support.appeal_max_concurrent_open',
        labelKey: 'linkrobins-support.admin.rate_limits.max_concurrent_appeals',
        helpKey: 'linkrobins-support.admin.rate_limits.max_concurrent_appeals_help',
        min: 0,
        defaultValue: '1',
      },
      {
        key: 'linkrobins-support.general_limit_per_window',
        labelKey: 'linkrobins-support.admin.rate_limits.max_general_per_window',
        helpKey: 'linkrobins-support.admin.rate_limits.max_general_per_window_help',
        min: 1,
        defaultValue: '10',
      },
      {
        key: 'linkrobins-support.general_window_hours',
        labelKey: 'linkrobins-support.admin.rate_limits.general_window_hours',
        helpKey: 'linkrobins-support.admin.rate_limits.general_window_hours_help',
        min: 1,
        defaultValue: '24',
      },
    ];

    return (
      <Form>
        <p className="helpText">{app.translator.trans('linkrobins-support.admin.rate_limits.intro')}</p>
        {fields.map((f) => (
          <div className="Form-group" key={f.key}>
            <label>{app.translator.trans(f.labelKey)}</label>
            <input
              type="number"
              className="FormControl"
              min={f.min}
              // Read and write the stream: it holds the live value.
              value={this.setting(f.key, f.defaultValue)()}
              oninput={(e: any) => {
                this.setting(f.key, f.defaultValue)(e.target.value);
              }}
            />
            <div className="helpText">{app.translator.trans(f.helpKey)}</div>
          </div>
        ))}
        <div className="Form-group Form-controls">{this.submitButton()}</div>
      </Form>
    );
  }

  _renderAutoCloseSection() {
    const key = 'linkrobins-support.auto_close_resolved_days';
    return (
      <Form>
        <p className="helpText">{app.translator.trans('linkrobins-support.admin.auto_close.intro')}</p>
        <div className="Form-group">
          <label>{app.translator.trans('linkrobins-support.admin.auto_close.days')}</label>
          <input
            type="number"
            className="FormControl"
            min={0}
            value={this.setting(key, '7')()}
            oninput={(e: any) => {
              this.setting(key, '7')(e.target.value);
            }}
          />
          <div className="helpText">{app.translator.trans('linkrobins-support.admin.auto_close.days_help')}</div>
        </div>
        <div className="Form-group">
          <label>{app.translator.trans('linkrobins-support.admin.auto_close.reminder_days')}</label>
          <input
            type="number"
            className="FormControl"
            min={0}
            value={this.setting('linkrobins-support.awaiting_reminder_days', '3')()}
            oninput={(e: any) => {
              this.setting('linkrobins-support.awaiting_reminder_days', '3')(e.target.value);
            }}
          />
          <div className="helpText">{app.translator.trans('linkrobins-support.admin.auto_close.reminder_days_help')}</div>
        </div>
        <div className="Form-group Form-controls">{this.submitButton()}</div>
      </Form>
    );
  }

  _renderAppealBansSection() {
    return [
      <p className="helpText">{app.translator.trans('linkrobins-support.admin.appeal_bans.intro')}</p>,
      <Button
        className="Button"
        icon="fas fa-list"
        onclick={() => {
          if (app.modal) app.modal.show(AppealBannedUsersModal);
        }}
      >
        {app.translator.trans('linkrobins-support.admin.appeal_bans.view_banned_button')}
      </Button>,
    ];
  }
}
