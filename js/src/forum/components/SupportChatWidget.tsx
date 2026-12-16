import app from 'flarum/forum/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import Link from 'flarum/common/components/Link';
import LinkButton from 'flarum/common/components/LinkButton';
import Dropdown from 'flarum/common/components/Dropdown';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import extractText from 'flarum/common/utils/extractText';
import { BASE_PATH, basePath, isGuest, readForumAttribute } from '../utils/helpers';
import { canCreateSupportTicket } from '../utils/permissions';
import { createTicket, loadCategories } from '../utils/api';
import supportChatSurfaces, { type SupportChatSurface, type SupportChatMenuItem } from '../supportChatSurface';

interface Article {
  id: string;
  title: string;
  content: string;
  path?: string;
}

interface Source {
  title: string;
  path: string;
}

type Message =
  | { role: 'user'; text: string }
  | { role: 'assistant'; kind: 'ai'; text: string; sources: Source[] }
  | { role: 'assistant'; kind: 'articles'; articles: Article[]; intro: string }
  | { role: 'assistant'; kind: 'sensitive' }
  | { role: 'assistant'; kind: 'noMatch' }
  | { role: 'assistant'; kind: 'error' };

function apiUrl(): string {
  try {
    return app.forum.attribute('apiUrl');
  } catch (e) {
    return '/api';
  }
}

/** The phone layout (see the max-width: 767px block in forum.less): the open chat fills the screen. */
function isPhone(): boolean {
  try {
    return window.matchMedia('(max-width: 767px)').matches;
  } catch (e) {
    return false;
  }
}

/** How many earlier messages go back to the server with each question (it caps them again). */
const HISTORY_LIMIT = 20;

/**
 * An AI reply drawn from a small, safe slice of Markdown: paragraphs, "-" / "1." lists, "#" headings
 * (shown as bold lines), **bold**, *italic*, `code` and wiki links. Nothing is ever inserted as HTML:
 * every piece becomes a Mithril node, so text the model writes cannot add markup.
 * Only a link to one of the articles the server named as a source is clickable; any other link
 * shows as its plain label.
 */
function renderReply(text: string, sources: Source[], onNavigate: () => void): any[] {
  const allowed = new Set(sources.map((source) => source.path));
  const inline = (line: string) => renderInline(line, allowed, onNavigate);
  const blocks: any[] = [];
  let list: { ordered: boolean; items: any[] } | null = null;
  let para: string[] = [];

  const flushPara = () => {
    if (para.length) {
      const lines: any[] = [];
      para.forEach((line, i) => {
        if (i > 0) lines.push(<br />);
        lines.push(...inline(line));
      });
      blocks.push(<p>{lines}</p>);
      para = [];
    }
  };
  const flushList = () => {
    if (list) {
      blocks.push(list.ordered ? <ol>{list.items}</ol> : <ul>{list.items}</ul>);
      list = null;
    }
  };

  for (const raw of text.replace(/\r\n?/g, '\n').split('\n')) {
    const line = raw.trim();
    const bullet = /^[-*•]\s+(.*)$/.exec(line);
    const numbered = /^\d{1,3}[.)]\s+(.*)$/.exec(line);
    const heading = /^#{1,6}\s+(.*)$/.exec(line);

    if (line === '') {
      flushPara();
      flushList();
    } else if (bullet || numbered) {
      flushPara();
      const ordered = !bullet;
      if (list && list.ordered !== ordered) flushList();
      if (!list) list = { ordered, items: [] };
      list.items.push(<li>{inline((bullet || numbered)![1])}</li>);
    } else if (heading) {
      flushPara();
      flushList();
      blocks.push(
        <p>
          <strong>{inline(heading[1])}</strong>
        </p>
      );
    } else {
      flushList();
      para.push(line);
    }
  }
  flushPara();
  flushList();

  return blocks;
}

/** One line of a reply: wiki links, **bold**, *italic* and `code`; everything else is plain text. */
function renderInline(text: string, allowed: Set<string>, onNavigate: () => void): any[] {
  const nodes: any[] = [];
  const pattern = /\[([^\]]{1,200})\]\((\/[^)\s]{1,200})\)|\*\*([^*]{1,300})\*\*|__([^_]{1,300})__|`([^`]{1,200})`|\*([^*\s][^*]{0,300})\*/g;
  let last = 0;
  let match: RegExpExecArray | null;

  while ((match = pattern.exec(text)) !== null) {
    if (match.index > last) nodes.push(text.slice(last, match.index));
    if (match[1] !== undefined) {
      nodes.push(
        allowed.has(match[2]) ? (
          <Link href={match[2]} onclick={onNavigate}>
            {match[1]}
          </Link>
        ) : (
          match[1]
        )
      );
    } else if (match[3] !== undefined || match[4] !== undefined) {
      nodes.push(<strong>{renderInline(match[3] ?? match[4], allowed, onNavigate)}</strong>);
    } else if (match[5] !== undefined) {
      nodes.push(<code>{match[5]}</code>);
    } else {
      nodes.push(<em>{renderInline(match[6], allowed, onNavigate)}</em>);
    }
    last = pattern.lastIndex;
  }
  if (last < text.length) nodes.push(text.slice(last));

  return nodes;
}

/**
 * Log a failed request by its status only.
 *
 * Flarum's RequestError keeps the request at err.options, including the
 * question or ticket text in its body, and the response body at
 * err.responseText. Logging the error object would put customer text in the
 * browser console even when forum debug is off.
 */
function logRequestFailure(label: string, err: any): void {
  const status = err && typeof err.status === 'number' ? err.status : 'unknown';
  console.error(`[linkrobins/support] ${label} failed (status: ${status})`);
}

/**
 * The support chat, bottom right on every forum page.
 *
 * It answers from the published wiki articles. When the site's AI is on, a model
 * writes a short reply from those articles; otherwise (and for billing or account
 * questions, which are never sent to a model) it lists the articles. The panel keeps
 * the conversation for the browser tab (sessionStorage, so it survives a reload) and sends the earlier messages with each
 * question. The reply arrives whole, with the typing indicator shown while it is
 * written (no streaming). Members can turn the
 * conversation into a support ticket; guests get article answers only and
 * are pointed at sign-in, because a guest ticket has no verified person
 * behind it and the chat must never collect account or payment details.
 */
export default class SupportChatWidget extends Component<any> {
  open = false;
  busy = false;
  messages: Message[] = [];
  suggestions: Article[] = [];
  suggestionsLoaded = false;
  draft = '';
  lastQuestion = '';
  _inputEl: HTMLInputElement | null = null;
  _launcherEl: HTMLElement | null = null;
  _panelEl: HTMLElement | null = null;
  /** Set when the person opens the chat or comes back to it, so the message box takes the cursor; never on a reload. */
  _wantFocus = false;
  private surface?: SupportChatSurface;
  private surfaceContext?: unknown;
  private ticketFromSurface = false;
  private detachSurface?: () => void;

  oninit(vnode: any) {
    super.oninit(vnode);
    this._restore();
    this.detachSurface = supportChatSurfaces.attach({
      openSurface: (surface, context) => {
        this.open = true;
        this.mode = 'chat';
        this._activateSurface(surface, context);
        this._save();
        m.redraw();
      },
      redraw: () => m.redraw(),
    });
  }

  onremove(vnode: any) {
    this.detachSurface?.();
    this._notifySurfaceClose();
    super.onremove(vnode);
  }

  _activateSurface(surface: SupportChatSurface, context?: unknown) {
    if (this.surface !== surface) this._notifySurfaceClose();
    this.surface = surface;
    this.surfaceContext = context;
    try {
      surface.onOpen?.(context);
    } catch {
      this._notifySurfaceClose();
    }
  }

  _notifySurfaceClose() {
    const surface = this.surface;
    this.surface = undefined;
    this.surfaceContext = undefined;
    try {
      surface?.onClose?.();
    } catch {
      // A failed clean-up must not prevent closing the widget.
    }
  }

  _activeSurface() {
    if (this.surface && !supportChatSurfaces.isAvailable(this.surface)) this._notifySurfaceClose();
    if (!this.surface && this.mode === 'chat') {
      const next = supportChatSurfaces.preferred();
      if (next) this._activateSurface(next);
    }
    return this.surface;
  }

  _surfaceMenu(): SupportChatMenuItem[] {
    try {
      const items = this.surface?.menuItems?.();
      return Array.isArray(items) ? items : [];
    } catch {
      return [];
    }
  }

  /** Only the ticket form is shared. Its fields always start blank for a companion. */
  _openTicketFromSurface(surface: SupportChatSurface) {
    if (!this.open || this.surface !== surface || !supportChatSurfaces.isAvailable(surface) || !this._canOpenTicket(isGuest())) return;
    this.ticketFromSurface = true;
    this.mode = 'ticket';
    this.createdTicketId = null;
    this.ticketError = null;
    this.ticketSubject = '';
    this.ticketBody = '';
    this.ticketCategoryId = this.categories?.length === 1 ? String(this.categories[0].id()) : '';
    this._loadCategories();
    m.redraw();
  }

  /** Where this tab keeps the chat, per signed-in person, so a reload shows the same conversation. */
  _storageKey(): string {
    const user = app.session && app.session.user;
    return 'lr-support-chat:' + basePath() + ':' + (user ? user.id() : 'guest');
  }

  /**
   * Bring back the conversation after a reload. It lives in sessionStorage: it survives a reload
   * in the same tab and is gone when the tab closes, so a shared computer does not keep it.
   */
  _restore() {
    try {
      const raw = window.sessionStorage.getItem(this._storageKey());
      const saved = raw ? JSON.parse(raw) : null;
      if (saved && Array.isArray(saved.messages)) {
        this.messages = saved.messages.filter((message: any) => message && message.role && message.kind !== 'error');
        this.open = !!saved.open;
        if (this.messages.length) this.suggestionsLoaded = true;
        if (this.open) {
          this._scrollToBottom();
          // Restored open with nothing said yet: the panel would otherwise show no suggestions.
          if (!this.messages.length && !supportChatSurfaces.preferred()) this._loadSuggestions();
        }
      }
    } catch (e) {
      // Storage can be blocked (private windows); the chat simply starts fresh.
    }
  }

  _save() {
    try {
      const messages = this.messages.filter((message: any) => message.kind !== 'error').slice(-40);
      window.sessionStorage.setItem(this._storageKey(), JSON.stringify({ messages, open: this.open }));
    } catch (e) {
      // Not saved; nothing else depends on it.
    }
  }

  /** Put the cursor back in the message box, so the next question can be typed straight away. */
  _focusInput() {
    this._wantFocus = false;
    setTimeout(() => {
      if (this.open && this._inputEl && document.activeElement !== this._inputEl) {
        this._inputEl.focus({ preventScroll: true } as any);
      }
    }, 0);
  }

  mode: 'chat' | 'ticket' = 'chat';
  categories: any[] | null = null;
  categoriesLoading = false;
  categoriesError = false;
  ticketSubject = '';
  ticketBody = '';
  ticketCategoryId = '';
  ticketSaving = false;
  ticketError: any = null;
  createdTicketId: string | null = null;

  _bodyEl: HTMLElement | null = null;

  view() {
    const guest = isGuest();

    return (
      <div className={'LinkRobinsSupportChat' + (this.open ? ' LinkRobinsSupportChat--open' : '')}>
        {this.open && this._renderPanel(guest)}
        <button
          type="button"
          className="LinkRobinsSupportChat-launcher"
          aria-label={extractText(app.translator.trans(this.open ? 'linkrobins-support.forum.chat.close' : 'linkrobins-support.forum.chat.open'))}
          aria-expanded={this.open}
          aria-controls="LinkRobinsSupportChat-panel"
          oncreate={(vnode: any) => {
            this._launcherEl = vnode.dom;
          }}
          onremove={() => {
            this._launcherEl = null;
          }}
          onclick={() => this._toggleOpen()}
        >
          <Icon name={this.open ? 'fas fa-times' : 'fas fa-comment-dots'} />
          {!this.open && (
            <span className="LinkRobinsSupportChat-launcherLabel">{app.translator.trans('linkrobins-support.forum.chat.launcher')}</span>
          )}
        </button>
      </div>
    );
  }

  _renderPanel(guest: boolean) {
    const surface = this._activeSurface();
    const menuItems = (this.mode === 'chat' ? this._surfaceMenu() : []).map((item) => (
      <Button key={'surface-' + item.key} icon={item.icon} className={item.className || 'Button'} onclick={item.onclick}>
        {item.label}
      </Button>
    ));
    if (!guest && menuItems.length) {
      menuItems.push(
        <LinkButton key="tickets" icon="fas fa-ticket-alt" href={basePath() + BASE_PATH} onclick={() => this._toggleOpen(false)}>
          {app.translator.trans('linkrobins-support.forum.chat.my_tickets')}
        </LinkButton>
      );
    }
    return (
      <section
        id="LinkRobinsSupportChat-panel"
        className="LinkRobinsSupportChat-panel"
        role="dialog"
        // A full-screen chat on a phone covers the page, so it behaves as a modal there; beside the page it does not.
        aria-modal={isPhone() ? 'true' : undefined}
        tabindex="-1"
        aria-label={extractText(app.translator.trans('linkrobins-support.forum.chat.title'))}
        oncreate={(vnode: any) => {
          this._panelEl = vnode.dom;
        }}
        onremove={() => {
          this._panelEl = null;
        }}
        onkeydown={(e: KeyboardEvent) => this._onKeydown(e)}
      >
        <header className="LinkRobinsSupportChat-header">
          <div className="LinkRobinsSupportChat-heading">
            <Icon name="fas fa-life-ring" />
            <span>{app.translator.trans('linkrobins-support.forum.chat.title')}</span>
          </div>
          <div className="LinkRobinsSupportChat-headerActions">
            {!guest && !menuItems.length && (
              <Link className="LinkRobinsSupportChat-ticketsLink" href={basePath() + BASE_PATH}>
                {app.translator.trans('linkrobins-support.forum.chat.my_tickets')}
              </Link>
            )}
            {surface && menuItems.length > 0 ? (
              <Dropdown
                className="LinkRobinsSupportChat-headerMenu"
                buttonClassName="Button--icon LinkRobinsSupportChat-menuToggle"
                menuClassName="Dropdown-menu--right"
                icon="fas fa-ellipsis-vertical"
                accessibleToggleLabel={extractText(app.translator.trans('linkrobins-support.forum.chat.menu'))}
              >
                {menuItems}
              </Dropdown>
            ) : null}
            <button
              type="button"
              className="LinkRobinsSupportChat-close"
              aria-label={extractText(app.translator.trans('linkrobins-support.forum.chat.close'))}
              onclick={() => this._toggleOpen()}
            >
              <Icon name="fas fa-times" />
            </button>
          </div>
        </header>

        {surface ? (
          <>
            <div className="LinkRobinsSupportChat-panelBody" style={{ display: this.mode === 'ticket' ? 'none' : undefined }}>
              {m(surface.component, {
                key: surface.id,
                context: this.surfaceContext,
                openTicket: this._canOpenTicket(guest) ? () => this._openTicketFromSurface(surface) : undefined,
                close: () => {
                  if (this.open && this.surface === surface) this._toggleOpen(false);
                },
              })}
            </div>
            {this.mode === 'ticket' ? this._renderTicket(guest) : null}
          </>
        ) : this.mode === 'ticket' ? (
          this._renderTicket(guest)
        ) : (
          this._renderChat(guest)
        )}
      </section>
    );
  }

  _renderChat(guest: boolean) {
    return (
      <>
        <div
          className="LinkRobinsSupportChat-body"
          aria-live="polite"
          oncreate={(vnode: any) => {
            this._bodyEl = vnode.dom;
            this._followNewMessages();
          }}
          onupdate={() => this._followNewMessages()}
          onremove={() => {
            this._bodyEl = null;
          }}
        >
          <div className="LinkRobinsSupportChat-intro">
            {app.translator.trans(guest ? 'linkrobins-support.forum.chat.intro_guest' : 'linkrobins-support.forum.chat.intro_member')}
            {readForumAttribute('supportChatAi') ? <p>{app.translator.trans('linkrobins-support.forum.chat.disclosure')}</p> : null}
          </div>

          {!guest && this._canOpenTicket(false) && (
            <div className="LinkRobinsSupportChat-actions">
              <Button className="Button Button--primary" icon="fas fa-ticket-alt" onclick={() => this._startTicket()}>
                {app.translator.trans('linkrobins-support.forum.chat.open_ticket')}
              </Button>
            </div>
          )}

          {this.suggestions.length > 0 && (
            <div className="LinkRobinsSupportChat-suggestions">
              <div className="LinkRobinsSupportChat-suggestionsTitle">{app.translator.trans('linkrobins-support.forum.chat.common_questions')}</div>
              {this.suggestions.map((article) =>
                article.path ? (
                  <Link
                    className="LinkRobinsSupportChat-suggestion"
                    key={'suggestion-' + article.id}
                    href={article.path}
                    onclick={() => this._toggleOpen(false)}
                  >
                    {article.title}
                  </Link>
                ) : null
              )}
            </div>
          )}

          {this.messages.map((message, index) => this._renderMessage(message, index, guest))}

          {this.busy && (
            <div className="LinkRobinsSupportChat-message LinkRobinsSupportChat-message--assistant LinkRobinsSupportChat-typing">
              <LoadingIndicator display="inline" />
              {app.translator.trans('linkrobins-support.forum.chat.thinking')}
            </div>
          )}
        </div>

        <form
          className="LinkRobinsSupportChat-composer"
          onsubmit={(e: any) => {
            e.preventDefault();
            this._send();
          }}
        >
          <input
            type="text"
            className="FormControl LinkRobinsSupportChat-input"
            value={this.draft}
            maxLength={500}
            oncreate={(vnode: any) => {
              this._inputEl = vnode.dom;
              if (this._wantFocus) this._focusInput();
            }}
            onremove={() => {
              this._inputEl = null;
            }}
            placeholder={extractText(app.translator.trans('linkrobins-support.forum.chat.placeholder'))}
            aria-label={extractText(app.translator.trans('linkrobins-support.forum.chat.placeholder'))}
            oninput={(e: any) => {
              this.draft = e.target.value;
            }}
          />
          <Button
            type="submit"
            className="Button Button--primary"
            disabled={this.busy || !this.draft.trim()}
            icon="fas fa-paper-plane"
            aria-label={extractText(app.translator.trans('linkrobins-support.forum.chat.send'))}
          />
        </form>
      </>
    );
  }

  _renderMessage(message: Message, index: number, guest: boolean) {
    if (message.role === 'user') {
      return (
        <div className="LinkRobinsSupportChat-message LinkRobinsSupportChat-message--user" key={'msg-' + index}>
          {message.text}
        </div>
      );
    }

    if (message.kind === 'ai') {
      return (
        <div
          className="LinkRobinsSupportChat-message LinkRobinsSupportChat-message--assistant LinkRobinsSupportChat-message--ai"
          key={'msg-' + index}
        >
          <div className="LinkRobinsSupportChat-reply">{renderReply(message.text, message.sources, () => this._toggleOpen(false))}</div>
          {this._canOpenTicket(guest) && this._renderTicketAction()}
        </div>
      );
    }

    if (message.kind === 'articles') {
      return (
        <div className="LinkRobinsSupportChat-message LinkRobinsSupportChat-message--assistant" key={'msg-' + index}>
          <p>{message.intro}</p>
          {message.articles.map((article) => (
            <div className="LinkRobinsSupportChat-article" key={'article-' + article.id}>
              <strong>{article.title}</strong>
              <p>{article.content}</p>
            </div>
          ))}
          {this._canOpenTicket(guest) && this._renderTicketAction()}
        </div>
      );
    }

    if (message.kind === 'sensitive') {
      return (
        <div className="LinkRobinsSupportChat-message LinkRobinsSupportChat-message--assistant" key={'msg-' + index}>
          <p>{app.translator.trans(guest ? 'linkrobins-support.forum.chat.sensitive_guest' : 'linkrobins-support.forum.chat.sensitive')}</p>
          {this._renderTicketAction()}
        </div>
      );
    }

    if (message.kind === 'noMatch') {
      return (
        <div className="LinkRobinsSupportChat-message LinkRobinsSupportChat-message--assistant" key={'msg-' + index}>
          <p>{app.translator.trans(guest ? 'linkrobins-support.forum.chat.no_match_guest' : 'linkrobins-support.forum.chat.no_match')}</p>
          {this._renderTicketAction()}
        </div>
      );
    }

    return (
      <div className="LinkRobinsSupportChat-message LinkRobinsSupportChat-message--assistant" key={'msg-' + index}>
        {app.translator.trans('linkrobins-support.forum.chat.error')}
      </div>
    );
  }

  _canOpenTicket(guest: boolean): boolean {
    return !guest && canCreateSupportTicket();
  }

  _renderTicketAction() {
    if (isGuest()) {
      return (
        <div className="LinkRobinsSupportChat-actions">
          <Button className="Button Button--primary" onclick={() => app.modal.show(() => import('flarum/forum/components/LogInModal'))}>
            {app.translator.trans('linkrobins-support.forum.chat.log_in')}
          </Button>
          {app.forum.attribute('allowSignUp') && (
            <Button className="Button" onclick={() => app.modal.show(() => import('flarum/forum/components/SignUpModal'))}>
              {app.translator.trans('linkrobins-support.forum.chat.sign_up')}
            </Button>
          )}
        </div>
      );
    }

    if (!this._canOpenTicket(false)) return null;

    return (
      <div className="LinkRobinsSupportChat-actions">
        <Button className="Button Button--primary" icon="fas fa-ticket-alt" onclick={() => this._startTicket()}>
          {app.translator.trans('linkrobins-support.forum.chat.open_ticket')}
        </Button>
      </div>
    );
  }

  _renderTicket(guest: boolean) {
    if (guest) {
      return (
        <div className="LinkRobinsSupportChat-body">
          <p className="LinkRobinsSupportChat-intro">{app.translator.trans('linkrobins-support.forum.chat.guest_ticket')}</p>
          <div className="LinkRobinsSupportChat-actions">
            <Button className="Button Button--primary" onclick={() => app.modal.show(() => import('flarum/forum/components/LogInModal'))}>
              {app.translator.trans('linkrobins-support.forum.chat.log_in')}
            </Button>
            <Button className="Button" onclick={() => this._backToChat()}>
              {app.translator.trans('linkrobins-support.forum.chat.back')}
            </Button>
          </div>
        </div>
      );
    }

    if (this.createdTicketId) {
      const ticketPath = basePath() + BASE_PATH + '/' + encodeURIComponent(this.createdTicketId);
      return (
        <div className="LinkRobinsSupportChat-body">
          <p className="LinkRobinsSupportChat-intro">{app.translator.trans('linkrobins-support.forum.chat.ticket_created')}</p>
          <div className="LinkRobinsSupportChat-actions">
            <Link className="Button Button--primary" href={ticketPath} onclick={() => this._toggleOpen(false)}>
              {app.translator.trans('linkrobins-support.forum.chat.view_ticket')}
            </Link>
            <Button className="Button" onclick={() => this._resetChat()}>
              {app.translator.trans('linkrobins-support.forum.chat.ask_another')}
            </Button>
          </div>
        </div>
      );
    }

    if (this.categoriesLoading) {
      return (
        <div className="LinkRobinsSupportChat-body">
          <LoadingIndicator />
        </div>
      );
    }

    if (this.categoriesError) {
      return (
        <div className="LinkRobinsSupportChat-body">
          <p className="LinkRobinsSupportChat-intro">{app.translator.trans('linkrobins-support.forum.chat.ticket_error')}</p>
          <div className="LinkRobinsSupportChat-actions">
            <Button className="Button" onclick={() => this._backToChat()}>
              {app.translator.trans('linkrobins-support.forum.chat.back')}
            </Button>
          </div>
        </div>
      );
    }

    if (this.categories !== null && this.categories.length === 0) {
      return (
        <div className="LinkRobinsSupportChat-body">
          <p className="LinkRobinsSupportChat-intro">{app.translator.trans('linkrobins-support.forum.chat.no_categories')}</p>
          <div className="LinkRobinsSupportChat-actions">
            <Button className="Button" onclick={() => this._backToChat()}>
              {app.translator.trans('linkrobins-support.forum.chat.back')}
            </Button>
          </div>
        </div>
      );
    }

    return (
      <form
        className="LinkRobinsSupportChat-body LinkRobinsSupportChat-ticketForm"
        onsubmit={(e: any) => {
          e.preventDefault();
          this._submitTicket();
        }}
      >
        <p className="LinkRobinsSupportChat-intro">
          {app.translator.trans(
            this.ticketFromSurface ? 'linkrobins-support.forum.chat.ticket_intro_blank' : 'linkrobins-support.forum.chat.ticket_intro'
          )}
        </p>

        {this.ticketError && <div className="Alert Alert--danger">{this._ticketErrorMessage()}</div>}

        <div className="Form-group">
          <label htmlFor="LinkRobinsSupportChat-ticket-category">{app.translator.trans('linkrobins-support.forum.chat.ticket_category')}</label>
          {/* Core's Select markup: FormControl hides the browser's arrow, the caret puts one back. */}
          <span className="Select">
            <select
              id="LinkRobinsSupportChat-ticket-category"
              className="Select-input FormControl"
              value={this.ticketCategoryId}
              disabled={this.ticketSaving}
              onchange={(e: any) => {
                this.ticketCategoryId = e.target.value;
              }}
            >
              <option value="">{app.translator.trans('linkrobins-support.forum.chat.ticket_category_choose')}</option>
              {(this.categories || []).map((category: any) => (
                <option value={String(category.id())} key={'category-' + category.id()}>
                  {category.name()}
                </option>
              ))}
            </select>
            <Icon name="fas fa-sort" className="Select-caret" />
          </span>
        </div>

        <div className="Form-group">
          <label htmlFor="LinkRobinsSupportChat-ticket-subject">{app.translator.trans('linkrobins-support.forum.chat.ticket_subject')}</label>
          <input
            id="LinkRobinsSupportChat-ticket-subject"
            type="text"
            className="FormControl"
            maxLength={200}
            value={this.ticketSubject}
            disabled={this.ticketSaving}
            oninput={(e: any) => {
              this.ticketSubject = e.target.value;
            }}
          />
        </div>

        <div className="Form-group">
          <label htmlFor="LinkRobinsSupportChat-ticket-message">{app.translator.trans('linkrobins-support.forum.chat.ticket_message')}</label>
          <textarea
            id="LinkRobinsSupportChat-ticket-message"
            className="FormControl"
            rows={6}
            value={this.ticketBody}
            disabled={this.ticketSaving}
            oninput={(e: any) => {
              this.ticketBody = e.target.value;
            }}
          />
        </div>

        <div className="LinkRobinsSupportChat-actions">
          <Button
            type="submit"
            className="Button Button--primary"
            loading={this.ticketSaving}
            disabled={this.ticketSaving || !this.ticketSubject.trim() || !this.ticketBody.trim() || !this.ticketCategoryId}
          >
            {app.translator.trans('linkrobins-support.forum.chat.ticket_submit')}
          </Button>
          <Button type="button" className="Button" disabled={this.ticketSaving} onclick={() => this._backToChat()}>
            {app.translator.trans('linkrobins-support.forum.chat.back')}
          </Button>
        </div>
      </form>
    );
  }

  _ticketErrorMessage() {
    try {
      const errors = this.ticketError && this.ticketError.response && this.ticketError.response.errors;
      if (errors && errors[0]) return errors[0].detail || errors[0].title;
    } catch (e) {}
    return extractText(app.translator.trans('linkrobins-support.forum.chat.ticket_error'));
  }

  /**
   * Open or close the panel. Closing it from the keyboard (Escape, the close button, the launcher) puts the focus back on the
   * launcher, where it started; closing it by following a link inside it does not, because the page has just changed.
   */
  _toggleOpen(returnFocus = true) {
    this.open = !this.open;
    if (this.open) {
      if (!this._activeSurface()) this._loadSuggestions();
      this._scrollToBottom();
      this._wantFocus = true;
      this._focusInput();
    } else {
      this._notifySurfaceClose();
    }
    this._save();
    m.redraw();

    if (!this.open && returnFocus) {
      try {
        // The launcher is hidden while the chat is open on a phone: draw it before focusing it.
        m.redraw.sync();
        if (this._launcherEl) this._launcherEl.focus({ preventScroll: true } as any);
      } catch (e) {
        // Focus is a courtesy; nothing depends on it.
      }
    }
  }

  /** Escape closes the chat; on a phone, where the chat is a full-screen modal, Tab stays inside it. */
  _onKeydown(e: KeyboardEvent) {
    if (e.key === 'Escape' && !e.defaultPrevented) {
      e.preventDefault();
      this._toggleOpen();
      return;
    }

    if (e.key !== 'Tab' || !this._panelEl || !isPhone()) return;

    const focusable = Array.from(
      this._panelEl.querySelectorAll<HTMLElement>(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled])'
      )
    ).filter((el) => el.offsetParent !== null);
    if (!focusable.length) return;

    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    const active = document.activeElement;
    if (e.shiftKey && (active === first || active === this._panelEl)) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && active === last) {
      e.preventDefault();
      first.focus();
    }
  }

  _loadSuggestions() {
    if (this.suggestionsLoaded) return;
    this.suggestionsLoaded = true;

    app
      .request({ method: 'POST', url: apiUrl() + '/linkrobins-support-chat', body: { question: '' } })
      .then((response: any) => {
        const attributes = (response && response.data && response.data.attributes) || {};
        this.suggestions = attributes.articles || [];
        m.redraw();
      })
      .catch(() => {
        // Suggestions are a convenience; the chat still works without them.
        this.suggestions = [];
      });
  }

  _send() {
    const text = this.draft.trim();
    if (!text || this.busy) return;

    const history = this._history();

    this.draft = '';
    this.lastQuestion = text;
    this.messages.push({ role: 'user', text });
    this._save();
    this.busy = true;
    this.suggestions = [];
    this.suggestionsLoaded = true;
    m.redraw();
    this._scrollToBottom();

    app
      .request({ method: 'POST', url: apiUrl() + '/linkrobins-support-chat', body: { question: text, history } })
      .then((response: any) => {
        const attributes = (response && response.data && response.data.attributes) || {};
        if (attributes.sensitive) {
          this.messages.push({ role: 'assistant', kind: 'sensitive' });
        } else if (attributes.aiAnswer) {
          this.messages.push({ role: 'assistant', kind: 'ai', text: attributes.aiAnswer, sources: attributes.aiSources || [] });
        } else if (attributes.articles && attributes.articles.length > 0) {
          this.messages.push({
            role: 'assistant',
            kind: 'articles',
            articles: attributes.articles,
            intro: extractText(app.translator.trans('linkrobins-support.forum.chat.answer_intro')),
          });
        } else {
          this.messages.push({ role: 'assistant', kind: 'noMatch' });
        }
      })
      .catch((err: any) => {
        logRequestFailure('chat request', err);
        this.messages.push({ role: 'assistant', kind: 'error' });
      })
      .then(() => {
        this.busy = false;
        this._save();
        m.redraw();
        this._scrollToBottom();
        this._focusInput();
      });
  }

  /**
   * The conversation so far, as the server wants it. Replies that were not written text (article lists,
   * a hand-off to a person) are sent as a short note so the turns still alternate; the server drops
   * anything sensitive again on its side. These notes are protocol text for the server and are never shown, so
   * they are not translated.
   */
  _history(): { role: 'user' | 'assistant'; text: string }[] {
    return this.messages.slice(-HISTORY_LIMIT).map((message) => {
      if (message.role === 'user') return { role: 'user', text: message.text };
      if (message.kind === 'ai') return { role: 'assistant', text: message.text };
      if (message.kind === 'articles')
        return { role: 'assistant', text: 'Showed these wiki articles: ' + message.articles.map((a) => a.title).join('; ') };
      if (message.kind === 'sensitive') return { role: 'assistant', text: 'Handed this to a person.' };
      if (message.kind === 'noMatch') return { role: 'assistant', text: 'Found nothing in the wiki for this.' };
      return { role: 'assistant', text: 'No reply.' };
    });
  }

  _startTicket() {
    this.ticketFromSurface = false;
    this.mode = 'ticket';
    this.createdTicketId = null;
    this.ticketError = null;
    this.ticketSubject = this.lastQuestion.slice(0, 200);
    this.ticketBody = this.messages
      .filter((message): message is { role: 'user'; text: string } => message.role === 'user')
      .map((message) => message.text)
      .join('\n\n');
    this._loadCategories();
    m.redraw();
  }

  _loadCategories() {
    if (this.categories !== null || this.categoriesLoading) return;

    this.categoriesLoading = true;
    this.categoriesError = false;

    loadCategories()
      .then((categories: any[]) => {
        const available = (categories || []).filter((category: any) => !category.canCreate || category.canCreate() !== false);
        this.categories = available;
        if (available.length === 1) {
          this.ticketCategoryId = String(available[0].id());
        }
        this.categoriesLoading = false;
        m.redraw();
      })
      .catch((err: any) => {
        logRequestFailure('chat category load', err);
        this.categoriesLoading = false;
        this.categoriesError = true;
        m.redraw();
      });
  }

  _submitTicket() {
    const subject = this.ticketSubject.trim();
    const body = this.ticketBody.trim();
    const category = (this.categories || []).find((item: any) => String(item.id()) === this.ticketCategoryId);

    if (!subject || !body || !category || this.ticketSaving) return;

    this.ticketSaving = true;
    this.ticketError = null;
    m.redraw();

    createTicket({ subject, firstPost: body, relationships: { category } })
      .then((ticket: any) => {
        this.ticketSaving = false;
        this.createdTicketId = ticket && ticket.id() ? String(ticket.id()) : null;
        m.redraw();
      })
      .catch((err: any) => {
        logRequestFailure('chat ticket create', err);
        this.ticketSaving = false;
        this.ticketError = err;
        m.redraw();
      });
  }

  _backToChat() {
    this._wantFocus = true;
    this.mode = 'chat';
    this.createdTicketId = null;
    this.ticketError = null;
    m.redraw();
  }

  _resetChat() {
    if (this.surface) {
      this._backToChat();
      return;
    }
    this._wantFocus = true;
    this.mode = 'chat';
    this.createdTicketId = null;
    this.messages = [];
    try {
      window.sessionStorage.removeItem(this._storageKey());
    } catch (e) {
      // Nothing saved to clear.
    }
    this.suggestions = [];
    this.suggestionsLoaded = false;
    this.lastQuestion = '';
    this.ticketSubject = '';
    this.ticketBody = '';
    this.ticketCategoryId = '';
    this._loadSuggestions();
    m.redraw();
  }

  _scrollToBottom() {
    // The DOM is only up to date after Mithril's next redraw, so the real scrolling happens in
    // _followNewMessages (oncreate / onupdate of the chat body). This just asks for one.
    this._pendingScroll = true;
  }

  _seenCount = 0;
  _seenBusy = false;
  _pendingScroll = false;

  /**
   * After a redraw: if a message was added or the "Looking…" dots appeared, bring it into view.
   * A new answer is scrolled so its first line shows (a long answer is read from the top);
   * anything else goes to the bottom.
   */
  _followNewMessages() {
    const body = this._bodyEl;
    if (!body) return;

    const count = this.messages.length;
    const grew = count > this._seenCount;
    const startedWaiting = this.busy && !this._seenBusy;
    const wanted = grew || startedWaiting || this._pendingScroll;

    this._seenCount = count;
    this._seenBusy = this.busy;
    this._pendingScroll = false;
    if (!wanted) return;

    const last = this.messages[count - 1] as any;
    const answer = grew && !this.busy && last && last.role !== 'user';
    const nodes = body.querySelectorAll('.LinkRobinsSupportChat-message');
    const lastNode = nodes[nodes.length - 1] as HTMLElement | undefined;

    if (answer && lastNode && lastNode.offsetHeight > body.clientHeight - 24) {
      body.scrollTop += lastNode.getBoundingClientRect().top - body.getBoundingClientRect().top - 12;
    } else {
      body.scrollTop = body.scrollHeight;
    }
  }
}
