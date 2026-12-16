# ControLlm Tariffler Bridge

Integration package connecting `axiomasoft/controllm-core` dual-valuation metering with `axiomasoft/tariffler-quotas`.

- Registers the `controllm.ai_credits` meter (`AiCreditsMeterDefinition`) via Packman's `MeterDefinition` plugin slot.
- Maps wire upper bounds and clamping plans (`CommerceUpperBoundsMapper`).
- Coordinates quota reservations, settlements, and corrections (`MeteredUsageCoordinator`).
