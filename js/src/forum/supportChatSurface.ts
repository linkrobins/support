import type Mithril from 'mithril';

export interface SupportChatMenuItem {
  key: string;
  label: string;
  icon?: string;
  onclick: () => void;
  className?: string;
}

export interface SupportChatSurfaceAttrs {
  context?: unknown;
  openTicket?: () => void;
  close: () => void;
}

export interface SupportChatSurface {
  id: string;
  available: () => boolean;
  component: Mithril.ComponentTypes<SupportChatSurfaceAttrs>;
  priority?: number;
  menuItems?: () => SupportChatMenuItem[];
  onOpen?: (context?: unknown) => void;
  onClose?: () => void;
}

interface ChatHost {
  openSurface(surface: SupportChatSurface, context?: unknown): void;
  redraw(): void;
}

/** Optional, local to this forum page. No messages or provider settings pass through the registry. */
export class SupportChatRegistry {
  private surfaces = new Map<string, SupportChatSurface>();
  private host: ChatHost | null = null;
  private pending: { surface: SupportChatSurface; context?: unknown } | null = null;

  registerSurface(surface: SupportChatSurface): () => void {
    if (!surface || typeof surface.id !== 'string' || !surface.id.trim() || !surface.component || typeof surface.available !== 'function') {
      throw new Error('A Support chat surface needs an id, available() and component.');
    }
    if (this.surfaces.has(surface.id)) throw new Error('This Support chat surface is already registered.');
    this.surfaces.set(surface.id, surface);
    this.host?.redraw();

    return () => {
      if (this.surfaces.get(surface.id) !== surface) return;
      this.surfaces.delete(surface.id);
      if (this.pending?.surface === surface) this.pending = null;
      this.host?.redraw();
    };
  }

  isAvailable(surface: SupportChatSurface): boolean {
    try {
      return this.surfaces.get(surface.id) === surface && !!surface.available();
    } catch {
      return false;
    }
  }

  preferred(): SupportChatSurface | undefined {
    return Array.from(this.surfaces.values())
      .sort((a, b) => (a.priority ?? 100) - (b.priority ?? 100) || a.id.localeCompare(b.id))
      .find((surface) => this.isAvailable(surface));
  }

  open(id: string, context?: unknown): boolean {
    const surface = this.surfaces.get(id);
    if (!surface || !this.isAvailable(surface)) return false;

    if (this.host) this.host.openSurface(surface, context);
    else this.pending = { surface, context };
    return true;
  }

  attach(host: ChatHost): () => void {
    this.host = host;
    const pending = this.pending;
    this.pending = null;
    if (pending && this.isAvailable(pending.surface)) host.openSurface(pending.surface, pending.context);

    return () => {
      if (this.host === host) this.host = null;
    };
  }
}

export default new SupportChatRegistry();
