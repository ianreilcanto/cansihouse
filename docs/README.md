# Project documentation

This folder is the documentation hub for the Cansi House 3 restaurant ordering system (ROS-POS). Start with the project [setup guide](../README.md) to install and run the app, then use this index to find a focused reference.

## Start here

- [System overview](overview.md) - components, user roles, core workflows and current implementation boundaries.
- [Local setup and operations](../README.md) — requirements, first-time setup, QR configuration, operational notes and checks.
- [API reference](api.md) — endpoint contract, authentication, request conventions and implementation status.
- [Database design](database-design.md) — schema relationships, constraints and design assumptions.

## Workflows and operations

- [Order lifecycle](order-lifecycle.md) - order batches, verification, preparation, serving and bill-out.
- [Roles and attendance](roles-and-attendance.md) - staff roles, permissions and timekeeping rules.
- [Zone percentage charge](ZONE-PERCENTAGE-CHARGE.md) - zone charge behavior and configuration.
- [Printer architecture](printer-architecture.md) - print queue design and current hardware limitations.
- [Local print agent architecture](local-print-agent-architecture.md) - recommended cloud, device, agent and printer topology.
- [Local print agent architecture PDF](local-print-agent-architecture.pdf) - printable architecture guide.
- [Waiter, cashier, and preparation station configuration](role-and-station-printer-configuration.md) - staff roles, device setup, station assignments, and printer configuration.
- [Waiter, cashier, and preparation station configuration PDF](role-and-station-printer-configuration.pdf) - printable configuration guide.
- [Namecheap Stellar Plus deployment](namecheap-stellar-plus-deployment.md) - deployment-specific guidance.
- [Existing system baseline](existing-system-baseline.md) - recorded baseline and known scope.
- [React Native Android cashier and waiter app task](copilot-react-native-android-cashier-waiter-task.md) - standalone AI implementation brief for a native staff app.
- [React Native Android app setup](../mobile/README.md) - native client setup, authentication, workflows, and limitations.

## Planning notes

Files prefixed `copilot-` capture implementation task briefs. They are planning/history, not proof that a feature is currently implemented. Check the live [API status](api.md#status) and [system overview](overview.md#implementation-status) before relying on a proposed behavior.

## Keeping these docs current

When changing a workflow, update the workflow reference and API contract in the same change. Keep setup instructions in the root README, link new reference pages here, and state whether a feature is implemented, disabled by configuration, or proposed. Never put credentials, live QR tokens, or production environment values in documentation.
