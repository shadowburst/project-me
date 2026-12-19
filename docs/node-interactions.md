# Selected mind map node

## Evidence

- **Selection.** [Miro](https://help.miro.com/hc/en-us/articles/360017730753-Mind-Map)
  shows branch controls on the node and offers commands for the selected node.
  Its expand control reveals children.
- **Input.** [Apple](https://developer.apple.com/design/human-interface-guidelines/pointing-devices)
  advises keeping the selection when touch reveals controls that appear on hover.
  [WAI buttons](https://www.w3.org/WAI/ARIA/apg/patterns/button/) support Enter and Space.
  [WCAG 2.5.7](https://www.w3.org/WAI/WCAG22/Understanding/dragging-movements.html)
  requires a single-pointer alternative for nonessential drag actions.
- **Destinations.** [Confluence](https://support.atlassian.com/confluence-cloud/docs/move-copy-and-hide-pages/)
  lets people browse the tree or search for a new parent.
  [Linear](https://linear.app/docs/search) matches issue IDs and title terms.
  The [WAI combobox](https://www.w3.org/WAI/ARIA/apg/patterns/combobox/)
  lets users explore matches and dismiss the list without accepting one.
- **History.** [Figma](https://help.figma.com/hc/en-us/articles/15023193382935-Compare-changes-in-Dev-Mode)
  lets users select a timeline entry to compare changes.
  [WAI](https://www.w3.org/WAI/tutorials/carousels/styling/) recommends visible
  navigation buttons because some people cannot swipe. In [Project Me](atlas.md#action-semantics),
  `version` detects concurrent writes. Even Undo increases it.

## Project recommendations

**Remove Expand.** On selection, keep the title, description and status in the
center. Show one row: **Edit · Move · Relate · Links · History**. Keep Add where
it is. Include rules and questions in Edit. Keep surrounding branches in place.

**Use hover for emphasis only.** One tap selects the node and reveals the same
actions as a click. Tab reaches each button. Show keyboard focus. Enter or Space
activates the button. Escape closes the active view and returns focus to its
button. Keep arrow keys local to the focused control.

**Use one destination picker.** Keep the source name visible. Let users browse
branches or search the whole project by title or reference. Show the path to
distinguish matches, for example `Launch · PM-42 · Marketing › Europe`.
Up/Down highlights a result. Enter or a tap moves the map there. Escape cancels
the picker. Only **Move here** or **Relate to this node** applies the change.

- **Move:** Offer Project root. Exclude the source and its descendants. Disable
  submission for the current parent.
- **Relate:** Exclude the source and existing relations. Keep the parent intact.

**Show node history horizontally.** Use one row, oldest on the left, latest
visible on the right. Show **Older** and **Newer** buttons alongside touch
scrolling. Keep scrolling inside the row so the map stays still. Each card
shows the author, time and changes. Read the [saved node state](atlas.md#application-contract)
on demand. Keep Undo in project history.
