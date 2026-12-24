# Choosing rows for the custom deliverable table

## Recommendation

**Use two visible text buttons for each set of activity types and the same pair above the whole list.** Every checkbox then answers one question, “Will this row print?” Both actions stay available when the selection is partial. This is a design judgment for this editor. [WAI-ARIA APG](https://www.w3.org/WAI/ARIA/apg/patterns/treeview/) recommends separate controls for important select-all and unselect-all operations in trees. [Semrush](https://developer.semrush.com/intergalactic/components/checkbox/checkbox) documents a related button for longer checkbox groups.

```text
Rows                                      3 of 6
Select all rows    Clear all rows

☑ Coaching · family total
    Select all types    Clear all types
    ☐ Coaching Session
    ☐ Monthly Coaching

☐ Training · family total
    Select all types    Clear all types
    ☑ Wraparound 101
    ☑ Wraparound 102
```

- Replace **All rows** with the two row buttons above the scroll area. They affect every total and type in this table, including rows out of view. Keep the [existing polite count](../resources/views/reports/modules/editor/partials/checklist.blade.php) and count printable rows only. [NN/g on bulk actions](https://www.nngroup.com/videos/bulk-actions-design-guidelines/) recommends select-all and clear feedback.
- Put the type buttons **below the total, aligned with the types**, inside a child-only fieldset with a visually hidden legend such as “Coaching activity types”. For one type, just show its checkbox. Use the house [inline button style](../DESIGN.md) and [group convention](form-conventions.md). [GOV.UK](https://design-system.service.gov.uk/components/checkboxes/) and [USWDS](https://designsystem.digital.gov/components/checkbox/) support the grouping. The placement and cutoff are local choices.
- In the example, **Clear all types** under Training leaves only Coaching’s total checked (1 of 6). **Select all types** under Coaching alone takes the original example to 5 of 6. Training’s total stays off in both cases. A single changing label like [Semrush’s](https://developer.semrush.com/intergalactic/components/checkbox/checkbox) would require selecting everything first to clear a partial selection.
- Use native `<button type="button">` elements [outside checkbox labels](https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Elements/label). Append visually hidden “ for Coaching” to each repeated action so its accessible name starts with the visible words. Tab follows reading order. Space or Enter runs a button and focus stays there. Space toggles one checkbox. No `aria-pressed`, tree roles or custom arrow keys. [APG button](https://www.w3.org/WAI/ARIA/apg/patterns/button/), [APG checkbox](https://www.w3.org/WAI/ARIA/apg/patterns/checkbox/), [WCAG Label in Name](https://www.w3.org/WAI/WCAG22/Understanding/label-in-name.html)

## Compared patterns

The links document behavior or guidance. Fit, risk and verdict are judgments for this checklist.

| Pattern | Who uses or describes it | Fits independent parent? | Risk of misreading | Verdict |
| --- | --- | --- | --- | --- |
| Two visible text buttons | [APG tree guidance](https://www.w3.org/WAI/ARIA/apg/patterns/treeview/) | Yes | Low when aligned with types and labeled by scope | Pick. One action in either direction, even from partial. |
| One changing text button | [Semrush](https://developer.semrush.com/intergalactic/components/checkbox/checkbox) recommends it above six or seven options | Yes | Low, but the available action changes | Saves a tab stop. Partial to empty takes two activations. |
| Separate **All Coaching types** checkbox | [APG mixed example](https://www.w3.org/WAI/ARIA/apg/patterns/checkbox/examples/checkbox-mixed/), [MUI Checkbox](https://mui.com/material-ui/react-checkbox/) | Yes, if it excludes the total | Medium. Two adjacent Coaching ticks, only one prints a row. | Useful for showing partial state, weaker for the one-tick rule. |
| Bulk selection menu | [PatternFly](https://www.patternfly.org/patterns/bulk-selection/) offers none, page and all | Yes | Medium. The actions are hidden until opened. | No page scope here to justify a menu. |
| Mixed family checkbox | [Carbon](https://carbondesignsystem.com/components/checkbox/usage/), [Atlassian](https://atlassian.design/components/checkbox/examples), [Android Compose](https://developer.android.com/develop/ui/compose/components/checkbox) | No | High. Partial types say nothing about whether the total prints. | Reject. The aggregate consumes the total’s control. |
| Independent tree checks | [Ant Tree](https://ant.design/components/tree/), [MUI X](https://mui.com/x/api/tree-view/simple-tree-view/) | Yes, for stored selection | High if the family still looks like a master switch | Keep independent values. A tree alone adds no scoped shortcut. |
| Shift-click range | [MUI X](https://mui.com/x/react-tree-view/simple-tree-view/selection/), [APG keyboard ranges](https://www.w3.org/WAI/ARIA/apg/patterns/treeview/) | Yes | Medium. Endpoints can cross families. | Optional accelerator only. No visible clear-group action. |
| Fieldset and legend with group selection | [GOV.UK](https://design-system.service.gov.uk/components/checkboxes/) and [USWDS](https://designsystem.digital.gov/components/checkbox/) cover grouping. [Carbon](https://carbondesignsystem.com/components/checkbox/usage/) covers bulk selection. | Yes, with the total outside | Low with an explicit types label | Use the grouping with buttons. A legend alone performs no action. |

## What the family checkbox should look like and say

Keep **Coaching · family total** in one clickable label. Use the same two-state checkbox as the types. Give the total text modest emphasis and indent the type controls together. Avoid a bare bold **Coaching** heading with a checkbox. [NN/g](https://www.nngroup.com/articles/checkboxes-design-guidelines/) describes nested parents as shortcuts for their children. [Atlassian’s example](https://atlassian.design/components/checkbox/examples) explicitly gives that parent no independent state.

The total needs its own submitted value. The [current group heading](../resources/views/reports/modules/editor/partials/checklist.blade.php) has none. [`syncChecklist`](../resources/js/report-builder.js#L883-L902) excludes it from the count, changes its members and derives its mixed state from them. Keep the total out of that logic. Selecting every type must leave an unchecked total visibly unchecked.

**Independent values and independent appearance are separate decisions.** [Ant Tree](https://ant.design/components/tree/) offers `checkStrictly` to unlink checks. [MUI X](https://mui.com/x/api/tree-view/simple-tree-view/) defaults both directions of `selectionPropagation` to false, yet its [selection guide](https://mui.com/x/react-tree-view/simple-tree-view/selection/) still describes an unselected ancestor with selected descendants as indeterminate. [Spectrum Checkbox](https://react-spectrum.adobe.com/v3/Checkbox.html) exposes an explicit visual override. None of those settings explains the printed total to a reader. The visible noun “family total” does that work here.

## Not found / uncertain

- I found no direct usability comparison for a printable subtotal alongside independently printable detail rows. The main cost of two buttons is two extra tab stops per multi-type family. Test a partial selection and a total-only selection with keyboard and screen-reader users before treating the wording as proven. [APG testing caution](https://www.w3.org/WAI/ARIA/apg/patterns/checkbox/examples/checkbox-mixed/)
- [Spectrum TreeView](https://react-spectrum.adobe.com/v3/TreeView.html) documents item checkboxes and [CheckboxGroup](https://react-spectrum.adobe.com/v3/CheckboxGroup.html) documents group labels. I found no prescribed visible cue for strict mode there or in [Ant Tree](https://ant.design/components/tree/). [Carbon Svelte TreeView](https://svelte.carbondesignsystem.com/components/TreeView) documents tri-state nodes. [Carbon table batch actions](https://carbondesignsystem.com/components/data-table/usage/) operate on already selected rows, a different step.
- [Material 3’s web guidelines](https://m3.material.io/components/checkbox/guidelines) required JavaScript in the research reader. The Google example above is from Android Compose. [MUI](https://mui.com/material-ui/react-checkbox/) is separate evidence.
