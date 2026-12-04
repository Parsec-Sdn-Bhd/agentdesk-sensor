import { mount } from './panel';

// The bundle's one global. The host application calls `AgentDeskWidget.mount({ endpoint, ... })` from its own report affordance.
(window as unknown as { AgentDeskWidget: { mount: typeof mount } }).AgentDeskWidget = { mount };
