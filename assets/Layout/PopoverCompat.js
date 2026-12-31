// Older browsers with popover support (e.g. Chrome 114) throw InvalidStateError on showPopover() for an open
// popover and hidePopover() for a closed one. Current browsers ignore both, and @material/web menus rely on it.
export function ignoreRepeatedPopoverCalls(proto = globalThis.HTMLElement?.prototype) {
  const { showPopover, hidePopover } = proto ?? {}
  if (!showPopover) return

  proto.showPopover = function (...args) {
    if (!this.matches(':popover-open')) showPopover.apply(this, args)
  }
  proto.hidePopover = function () {
    if (this.matches(':popover-open')) hidePopover.call(this)
  }
}
