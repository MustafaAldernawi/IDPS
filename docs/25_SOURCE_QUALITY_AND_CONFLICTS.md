# 25 — Current data quality, known discrepancies and unresolved definitions

| Issue | Source / period | Rule for developer |
|---|---|---|
| Annual crude sum vs `semi-actual` presentation | 2023: Excel month sum about 4,957,110.798 t; presentation semi-actual ~4,918,909 t | Keep both with status/issue date; no overwrite until engineering reconciliation |
| 1-ton monthly component differences | Selected 2022/2023 workbook rows | Flag `needs_review` preserving source cell and aggregate formula |
| Six-ton fuel annual mismatch | 2023 workbook | Do not silently overwrite; show discrepancy in reconciliation UI |
| `#REF!` formulas | 2023 price worksheet | Exclude from forecast dataset |
| Old 2022-12-28 refinery outage | 2022 December PDF | Event date verified; **exact downtime duration is unknown** |
| Flare meter reliability | 2022 report indicates flare meters malfunction | Missing/zero is not evidence of zero physical flare |
| Assay vs plant Yield | Lab 2019/2020 Sharara/Hamada assays | Do not use distillation cuts as direct final product yield or as time-changing readings |
| 2024/2025 files | 2024 annual, 2025 Jan–Aug cumulative, Dec monthly | No fabrication of missing months; only explicitly month-scoped facts become month rows |
| Metric `total_actual_t` in provisional CSV | Column from extraction | Must verify mapping to total fuel consumption versus reported total before import |
| Blended vs unblended gasoline | 2025 December shows extra MTBE after refinery stream | Separate stage/product type when reconciling target and actual; avoid double counting |

### Added 2026-12-31 from files supplied by the owner

| Issue | Source / period | Rule for developer |
|---|---|---|
| Planned gasoline recipe | Target decks for 2024 and 2026 | 80% reformate, 10% light naphtha, 10% MTBE **by volume**. A planning basis, not a batch limit; do not apply it to tonnes |
| MTBE consumption | 2024 annual deck, chemicals slide | Prints 970 kg and 0 litres, which repeats the dye and antioxidant rows; the gasoline-pool slide reports 27,148 t. Do not import the chemicals row |
| Octane-improver target share | 2025 Jan–Aug deck, gasoline slide | Prints 9.89%; 39,840 of 437,145 t is 9.11%. Recalculate, keep the printed value as evidence |
| Internal electricity generation | 2020 Jan–Aug deck | Steam generators 7,594 and internal total 7,468 disagree. Units are printed as MW for what appears to be energy; confirm MWh |
| Local distribution | 2020 Jan–Aug deck | Local product leaves by road and by sea; export by sea. Crude of other owners is also exported through the refinery berths |
| Crude exports | 2020 Jan–Aug deck | Sharara 628,882 t / 4,875,516 bbl, and Wafa 288,482 t / 2,356,012 bbl re-exported from the Akakus depot. Both units are printed; keep both, do not convert. Akakus crude does not pass through refinery tank balances unless a document says so |
| Berth 1 occupancy | 2020 Jan–Aug deck | 86.39% occupied plus 12.50%, 0.51% and 1.20% closed adds up to 100.60%. The reasons may overlap or be rounded; keep the printed values as evidence |
| Refinery service factor | 2020 Jan–Aug deck | Prints 11.58%, but its own 29 operating days of 244 give 11.89%. Recalculate, keep the printed value as evidence |
| Refinery operating days | 2020 Jan–Aug deck | Downtime is the average of the two distillation units. The system records each unit separately; an averaged refinery figure needs approval |
| Zawiya asphalt yields | Target decks 2021, 2024, 2026 | 55% asphalt, 43.5% vacuum gas oil, 1.5% loss by weight. A planning basis; Jan–Aug 2025 actuals were 58.88%, 37.50% and 3.62% |

## What must be approved before live operations

1. The definitive semantic mapping for all 35 columns and original worksheet cells.
2. Product taxonomy: crude processing stage, distillation streams, blended final products.
3. KPI denominator / fuel energy conversion / loss measurement scope (flare/non-visible).
4. Which annual/semi-actual reports supersede which releases; date of each report.
5. Source event timestamp and accuracy; *no* inferred hours of shutdown.

**Until then:** all 2021–2023 data and trained research artifacts remain `provisional`/`research_only`. No false precision in management dashboard.
