# Completeness and quality report — EndoMet & Gastro question bank v1.0.0

Generated 2026-12-16 by `tools/bank/finalize_bank.php`. Figures are computed from the deliverable files, not typed by hand.

## 1. Coverage statement

- Documents received: **14** question sources (+ 16 auxiliary files: macOS `._` sidecars and the project specification, none containing questions).
- Documents fully processed: **14** / 14. Inaccessible: 0.
- Pages / sections inspected: **150** units (97 extraction chunks); audited by an independent second pass: **97** chunks.
- Question occurrences extracted: **2939**. First pass total 2939; independent second-pass total 2937; final reconciled 2939.
- Audit discrepancies found: 39 (resolved 38, unresolved 1). Questions recovered by the second pass (type `missing_question`): 0.
- Audit status of chunks: reconciled 20, reconciled with documented uncertainties 77, unresolved 0.
- Occurrence status: no_options 722, complete 2143, incomplete 71, partially_illegible 3. Occurrences with a recorded extraction uncertainty: 1182.
- Deterministic checks (`tools/bank/build_occurrences.php`): every non-empty paragraph of every Word source lies inside a question occurrence or a declared non-question range; every scanned page is accounted for; every raw stem and option text is a literal substring of its source paragraphs. Hard failures: **0**. Not text-checkable (transcribed from images/scans): 153 occurrences in Word files plus all occurrences of the scanned PDFs.

**What this does and does not prove.** The audit coverage above is documented and reproducible, and no coverage discrepancy is open. It is not an absolute guarantee: questions transcribed from images (SRC-002, SRC-007, SRC-012 and two photographs in SRC-001) were read twice by independent AI passes but cannot be verified by a text comparison, and SRC-007 consists of low-resolution screenshots. See `unresolved_issues.csv` (1936 rows).

## 2. Per-source reconciliation

| Source | File | Kind | Units | Occurrences |
|---|---|---|---|---|
| SRC-001 | 00 Endocrine metabolic and gastroenteric diseases.docx | compilation | 900 paragraphs (761 non-empty) | 489 |
| SRC-002 | 13 gennaio 2025 (96_100).pdf | exam_session | 50 pages | 102 |
| SRC-003 | Copia di EMG written test january 2024 - most of the new mcqs (don_t look at the answers).docx | exam_session | 697 paragraphs (697 non-empty) | 56 |
| SRC-004 | Exam 16th February 2023 (do not look at the answers).docx | exam_session | 1569 paragraphs (1172 non-empty) | 100 |
| SRC-005 | Exam 18th February 2022 (SOME ANSWERS ARE WRONG!)(2).docx | exam_session | 1364 paragraphs (964 non-empty) | 100 |
| SRC-006 | Exam 18th February 2022 (SOME ANSWERS ARE WRONG!).docx | exam_session | 1364 paragraphs (963 non-empty) | 100 |
| SRC-007 | Exam 19th February 2024.docx | exam_session | 21 paragraphs (21 non-empty) | 43 |
| SRC-008 | Gastro&Endo February 2023 update(1).docx | compilation | 1707 paragraphs (1705 non-empty) | 433 |
| SRC-009 | Gastro&Endo February 2023 update-2.docx | compilation | 1708 paragraphs (1708 non-empty) | 434 |
| SRC-010 | Gastro&Endo February 2023 update.docx | compilation | 1713 paragraphs (1709 non-empty) | 434 |
| SRC-011 | January 2026- 92_100.PDF.docx | exam_session | 1116 paragraphs (1116 non-empty) | 100 |
| SRC-012 | January 2026- 92_100.PDF.pdf | exam_session | 26 pages | 100 |
| SRC-013 | writtenquestions .docx | compilation | 1232 paragraphs (996 non-empty) | 224 |
| SRC-014 | writtenquestions_.docx | compilation | 1233 paragraphs (996 non-empty) | 224 |
| | | | **total** | **2939** |

Source families (copies/versions/OCR of one another, counted once as evidence): SRC-008/009/010; SRC-013/014; SRC-005/006; SRC-011/012.

## 3. Canonical layer

- Total source occurrences: **2939**
- Total canonical questions: **1083**
- Duplicate occurrences consolidated: **1856**
- Variant groups preserved: **130** (containing 313 questions kept as distinct records)
- Questions with answer options (MCQ-type): 540; without options (recalled questions and oral topic prompts): 543
- Asked in two or more dated exam sessions (high-yield): 125

### Questions by subject

| | Questions |
|---|---|
| A — Internal Medicine | 308 |
| B — General Surgery | 145 |
| C — Endocrinology | 235 |
| D — Gastroenterology | 389 |
| X — Other / Outside official syllabus | 6 |

### Questions by topic

| | Questions |
|---|---|
| A1 — Diabetes mellitus | 44 |
| A10 — Porphyrias | 20 |
| A11 — Hyperbilirubinemias | 20 |
| A2 — Disorders of lipoprotein metabolism | 25 |
| A3 — Arterial hypertension | 34 |
| A4 — Purines and pyrimidines | 28 |
| A5 — Homocysteine | 17 |
| A6 — Inherited metabolic disorders | 9 |
| A7 — Acquired metabolic disorders | 16 |
| A8 — Iron and copper metabolism | 71 |
| A9 — Alpha-1 antitrypsin deficiency | 24 |
| B1 — Esophagus | 25 |
| B2 — Stomach | 21 |
| B3 — Gut / Small intestine | 24 |
| B4 — Colon and rectum | 43 |
| B5 — Pancreas | 10 |
| B6 — Liver and gallbladder | 22 |
| C1 — Endocrine system | 20 |
| C2 — Hypothalamic–pituitary axes | 70 |
| C3 — Thyroid gland | 28 |
| C4 — Parathyroid glands and metabolic osteopathies | 12 |
| C5 — Adrenal glands | 54 |
| C6 — Gonads | 35 |
| C7 — Growth and puberty disorders | 6 |
| C8 — MEN and APS | 10 |
| D1 — Esophageal diseases and motility | 118 |
| D2 — Gastric diseases | 130 |
| D3 — Intestinal diseases | 93 |
| D4 — Liver diseases | 48 |
| X1 — Outside the official syllabus | 1 |
| X2 — Unclassifiable / insufficient information | 5 |

### Questions by subtopic

| | Questions |
|---|---|
| A1.0 — A1 / General / other | 5 |
| A1.1 — A1 / Diagnosis and classification | 12 |
| A1.2 — A1 / Pathophysiology | 12 |
| A1.3 — A1 / Management and therapies | 1 |
| A1.4 — A1 / Acute complications | 8 |
| A1.5 — A1 / Chronic complications | 5 |
| A1.6 — A1 / Guidelines | 1 |
| A10.0 — A10 / General / other | 3 |
| A10.1 — A10 / Heme biosynthetic pathway | 1 |
| A10.2 — A10 / Associated metabolic and enzymatic disorders | 16 |
| A11.0 — A11 / General / other | 20 |
| A2.0 — A2 / General / other | 1 |
| A2.1 — A2 / Diagnosis and classification | 12 |
| A2.2 — A2 / Pathophysiology | 10 |
| A2.3 — A2 / Management and therapies | 1 |
| A2.4 — A2 / Guidelines | 1 |
| A3.0 — A3 / General / other | 9 |
| A3.1 — A3 / Clinical approach to arterial hypertension | 23 |
| A3.4 — A3 / Management and therapies | 2 |
| A4.1 — A4 / Metabolism and associated disorders | 28 |
| A5.1 — A5 / Metabolism and associated disorders | 17 |
| A6.1 — A6 / Inborn errors of metabolism | 7 |
| A6.2 — A6 / Screening | 2 |
| A7.0 — A7 / General / other | 4 |
| A7.1 — A7 / Neoplastic cachexia | 12 |
| A8.0 — A8 / General / other | 4 |
| A8.1 — A8 / Inherited and acquired disorders | 11 |
| A8.2 — A8 / Hemochromatosis | 35 |
| A8.3 — A8 / Iron-loading anemia | 1 |
| A8.4 — A8 / Anemia of chronic disease | 7 |
| A8.5 — A8 / Wilson disease | 13 |
| A9.0 — A9 / General / other | 24 |
| B1.0 — B1 / General / other | 4 |
| B1.1 — B1 / Gastroesophageal reflux disease and its complications: surgical perspective | 15 |
| B1.2 — B1 / Esophageal diverticula | 2 |
| B1.3 — B1 / Achalasia: surgical perspective | 4 |
| B2.0 — B2 / General / other | 2 |
| B2.1 — B2 / Peptic ulcer and complicated ulcer disease: surgical management | 7 |
| B2.2 — B2 / Early gastric cancer: surgical perspective | 1 |
| B2.4 — B2 / Acute and chronic upper gastrointestinal bleeding | 11 |
| B3.0 — B3 / General / other | 6 |
| B3.1 — B3 / Physiopathology and clinical manifestations of intestinal malabsorption | 2 |
| B3.3 — B3 / Meckel’s diverticulum | 2 |
| B3.4 — B3 / Intestinal obstruction | 8 |
| B3.5 — B3 / Mesenteric ischemia | 6 |
| B4.0 — B4 / General / other | 9 |
| B4.1 — B4 / Physiopathology | 2 |
| B4.10 — B4 / Colon and rectal neoplasms: surgical management | 3 |
| B4.2 — B4 / Complicated diverticular disease | 13 |
| B4.3 — B4 / Appendicitis | 3 |
| B4.6 — B4 / Constipation | 1 |
| B4.7 — B4 / Colon polyps | 4 |
| B4.8 — B4 / Crohn’s disease: surgical management | 6 |
| B4.9 — B4 / Ulcerative colitis: surgical management | 2 |
| B5.1 — B5 / Acute pancreatitis | 9 |
| B5.2 — B5 / Chronic pancreatitis | 1 |
| B6.1 — B6 / Diagnostic approach to liver diseases | 1 |
| B6.2 — B6 / Differential diagnosis of jaundice | 9 |
| B6.3 — B6 / Symptomatic gallbladder stones | 11 |
| B6.4 — B6 / Liver cirrhosis | 1 |
| C1.2 — C1 / General anatomy and physiology | 4 |
| C1.3 — C1 / Hormone synthesis and secretion | 10 |
| C1.4 — C1 / Hormonal action and physiological function | 6 |
| C2.0 — C2 / General / other | 17 |
| C2.1 — C2 / Hyperprolactinemia | 15 |
| C2.2 — C2 / Acromegaly | 15 |
| C2.3 — C2 / Cushing’s disease | 5 |
| C2.4 — C2 / Hypopituitarism | 5 |
| C2.5 — C2 / Diabetes insipidus | 9 |
| C2.6 — C2 / Syndrome of inappropriate antidiuretic hormone secretion (SIADH) | 4 |
| C3.0 — C3 / General / other | 4 |
| C3.1 — C3 / Hypothyroidism | 4 |
| C3.2 — C3 / Hyperthyroidism | 10 |
| C3.3 — C3 / Benign thyroid nodules | 2 |
| C3.4 — C3 / Malignant thyroid nodules | 8 |
| C4.0 — C4 / General / other | 5 |
| C4.1 — C4 / Primary hyperparathyroidism | 3 |
| C4.2 — C4 / Secondary hyperparathyroidism | 1 |
| C4.3 — C4 / Hypoparathyroidism | 1 |
| C4.4 — C4 / Osteoporosis | 2 |
| C5.0 — C5 / General / other | 4 |
| C5.1 — C5 / Cushing’s syndrome | 10 |
| C5.2 — C5 / Hyperaldosteronism | 12 |
| C5.3 — C5 / Pheochromocytoma | 8 |
| C5.4 — C5 / Addison’s disease | 19 |
| C5.5 — C5 / Congenital adrenal hyperplasia | 1 |
| C6.0 — C6 / General / other | 4 |
| C6.1 — C6 / Disorders of sexual differentiation | 10 |
| C6.2 — C6 / Male hypogonadism | 10 |
| C6.3 — C6 / Female hypogonadism | 3 |
| C6.4 — C6 / Disorders of the menstrual cycle | 8 |
| C7.0 — C7 / General / other | 3 |
| C7.1 — C7 / Short stature | 3 |
| C8.1 — C8 / Multiple endocrine neoplasia | 4 |
| C8.2 — C8 / Autoimmune polyendocrine syndromes | 6 |
| D1.0 — D1 / General / other | 25 |
| D1.1 — D1 / Dysphagia | 8 |
| D1.2 — D1 / Achalasia | 47 |
| D1.3 — D1 / Benign esophageal tumors | 5 |
| D1.4 — D1 / Malignant esophageal tumors | 33 |
| D2.0 — D2 / General / other | 6 |
| D2.1 — D2 / Acute gastritis | 12 |
| D2.2 — D2 / Chronic gastritis | 15 |
| D2.3 — D2 / Peptic ulcer disease | 25 |
| D2.4 — D2 / Gastroesophageal reflux disease | 56 |
| D2.5 — D2 / Gastric cancer | 16 |
| D3.0 — D3 / General / other | 9 |
| D3.1 — D3 / Coeliac disease | 61 |
| D3.2 — D3 / Crohn’s disease | 9 |
| D3.3 — D3 / Ulcerative colitis | 5 |
| D3.4 — D3 / Irritable bowel syndrome | 9 |
| D4.0 — D4 / General / other | 22 |
| D4.1 — D4 / Acute viral hepatitis | 22 |
| D4.5 — D4 / Wilson disease | 4 |
| X1.0 — X1 / General / other | 1 |
| X2.0 — X2 / General / other | 5 |

## 4. Answer reliability

No source contains an official answer key: every source answer is a student's mark or a student's selection during the exam. External verification against medical literature was **not** performed, so no question is labelled medically verified and `medical_references` is empty throughout. Each question was answered blind by one AI reviewer and then adjudicated by a second AI reviewer who saw the source marks.

- Questions with verified answers (external references): **0**
- Trusted tier (source mark = blind review = adjudication, high confidence, complete MCQ): **282**
- Provisional answers: **256**
- MCQs with no usable answer: **2**
- Conflicting answers (sources disagree with each other or with the medical review): **18**
- Incomplete questions: **59**
- Low-confidence classifications: **32**

### By answer status

| | Questions |
|---|---|
| ai_proposed | 353 |
| ambiguous_or_defective | 209 |
| conflicting | 18 |
| potentially_outdated | 27 |
| student_provided | 476 |

### By scoring tier

| | Questions |
|---|---|
| provisional | 256 |
| self_assessed | 543 |
| trusted | 282 |
| unscorable | 2 |

### By completeness

| | Questions |
|---|---|
| complete | 526 |
| incomplete | 59 |
| no_options | 197 |
| topic_prompt_only | 301 |

### By shuffle safety

| | Questions |
|---|---|
| fixed_order | 15 |
| not_applicable | 543 |
| partial_shuffle_pinned_last | 52 |
| safe | 473 |

### By question type

| | Questions |
|---|---|
| matching | 1 |
| multiple_correct | 18 |
| open_ended | 53 |
| other | 6 |
| recalled_no_options | 182 |
| single_best_answer | 515 |
| topic_prompt | 302 |
| true_false | 6 |

## 5. Acceptance criteria

| Criterion | Result | Detail |
|---|---|---|
| 1. Every supplied source is represented in the source inventory | PASS | 14 source files on disk, 14 in sources.json; not accessible: 0 |
| 2. Every accessible page or section has an audit status | PASS | 150 page/section units in 97 chunks; unaudited chunks: 0; coverage gaps: 0 |
| 3. Every extracted occurrence has a unique occurrence ID | PASS | 2939 occurrences, 2939 unique IDs |
| 4. Every occurrence maps to a canonical question | PASS | 0 unmapped, 0 mapped to more than one question |
| 5. Every canonical question has at least one valid source occurrence | PASS | 0 questions without a valid occurrence |
| 6. Every option has a valid stable identifier | PASS | 0 invalid or duplicate option IDs |
| 7. Every stored answer references an existing option | PASS | 0 questions with a dangling answer reference |
| 8. Every question has a subject classification or an explicit unresolved classification | PASS | 0 questions without classification |
| 9. No required media files are missing without an explicit quality flag | PASS | 93 media files in manifest; 0 unflagged missing references |
| 10. No duplicate IDs or orphan records | PASS | 1083 question IDs, 1083 unique; 0 dangling cross-references |
| 11. Counts reconcile across source inventory, occurrence database and canonical database | PASS | occurrences 2939 = sum over sources 2939 = sum over canonical questions 2939; audited final count 2939 |

Overall: **all criteria pass**.
