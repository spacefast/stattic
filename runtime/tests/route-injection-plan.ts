// `sdk.plan` as the route carries it: the shared contract, so the engine's
// tests build plans the control plane can send (the default profile, the
// optional file-Off profile, and per-version entries the engine still reads).
export type {
  RouteInjectionPlan,
  RouteInjectionPlanEntry,
} from "../../packages/common/src/contracts/injection.ts";
