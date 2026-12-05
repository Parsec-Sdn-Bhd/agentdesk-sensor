import { mount } from './panel';

// The bundle's one global. The host application calls `RunResqWidget.mount({ endpoint, ... })` from its own report affordance.
(window as unknown as { RunResqWidget: { mount: typeof mount } }).RunResqWidget = { mount };
