import type { TicketTypeRegistry } from '../common/ticketTypes';

declare module 'flarum/common/Application' {
  export default interface Application {
    supportChat?: Pick<import('../forum/supportChatSurface').SupportChatRegistry, 'registerSurface' | 'open'>;
    support?: { ticketTypes: TicketTypeRegistry };
  }
}
