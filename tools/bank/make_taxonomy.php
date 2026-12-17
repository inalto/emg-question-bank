<?php
/** Writes bank/taxonomy.json from the official syllabus (section 9 of the master prompt). */
$T = [
    'A' => ['Internal Medicine', [
        'A1' => ['Diabetes mellitus', ['Diagnosis and classification', 'Pathophysiology', 'Management and therapies', 'Acute complications', 'Chronic complications', 'Guidelines']],
        'A2' => ['Disorders of lipoprotein metabolism', ['Diagnosis and classification', 'Pathophysiology', 'Management and therapies', 'Guidelines']],
        'A3' => ['Arterial hypertension', ['Clinical approach to arterial hypertension', 'Resistant hypertension', 'Malignant hypertension', 'Management and therapies', 'Guidelines'],
            'Pheochromocytoma and aldosterone-producing adenoma are excluded from this topic and primarily classified under Endocrinology.'],
        'A4' => ['Purines and pyrimidines', ['Metabolism and associated disorders']],
        'A5' => ['Homocysteine', ['Metabolism and associated disorders']],
        'A6' => ['Inherited metabolic disorders', ['Inborn errors of metabolism', 'Screening']],
        'A7' => ['Acquired metabolic disorders', ['Neoplastic cachexia']],
        'A8' => ['Iron and copper metabolism', ['Inherited and acquired disorders', 'Hemochromatosis', 'Iron-loading anemia', 'Anemia of chronic disease', 'Wilson disease']],
        'A9' => ['Alpha-1 antitrypsin deficiency', []],
        'A10' => ['Porphyrias', ['Heme biosynthetic pathway', 'Associated metabolic and enzymatic disorders']],
        'A11' => ['Hyperbilirubinemias', []],
    ]],
    'B' => ['General Surgery', [
        'B1' => ['Esophagus', ['Gastroesophageal reflux disease and its complications: surgical perspective', 'Esophageal diverticula', 'Achalasia: surgical perspective', 'Preneoplastic lesions and carcinomas: surgical aspects']],
        'B2' => ['Stomach', ['Peptic ulcer and complicated ulcer disease: surgical management', 'Early gastric cancer: surgical perspective', 'Gastric neoplasms: surgical perspective', 'Acute and chronic upper gastrointestinal bleeding']],
        'B3' => ['Gut / Small intestine', ['Physiopathology and clinical manifestations of intestinal malabsorption', 'Chronic diarrhea', 'Meckel’s diverticulum', 'Intestinal obstruction', 'Mesenteric ischemia']],
        'B4' => ['Colon and rectum', ['Physiopathology', 'Complicated diverticular disease', 'Appendicitis', 'Appendicular mucocele', 'Obstruction', 'Constipation', 'Colon polyps', 'Crohn’s disease: surgical management', 'Ulcerative colitis: surgical management', 'Colon and rectal neoplasms: surgical management']],
        'B5' => ['Pancreas', ['Acute pancreatitis', 'Chronic pancreatitis', 'Pancreatic cancer']],
        'B6' => ['Liver and gallbladder', ['Diagnostic approach to liver diseases', 'Differential diagnosis of jaundice', 'Symptomatic gallbladder stones', 'Liver cirrhosis', 'Chronic liver failure', 'Primary liver tumors', 'Secondary liver tumors']],
        'B7' => ['Thyroid gland (surgery)', ['Surgical treatment of benign thyroid diseases', 'Surgical treatment of malignant thyroid diseases']],
        'B8' => ['Adrenal glands (surgery)', ['Surgical approaches to Cushing’s syndrome', 'Hyperaldosteronism', 'Pheochromocytoma', 'Adrenal incidentalomas', 'Malignant adrenal diseases']],
    ]],
    'C' => ['Endocrinology', [
        'C1' => ['Endocrine system', ['Definition', 'General anatomy and physiology', 'Hormone synthesis and secretion', 'Hormonal action and physiological function']],
        'C2' => ['Hypothalamic–pituitary axes', ['Hyperprolactinemia', 'Acromegaly', 'Cushing’s disease', 'Hypopituitarism', 'Diabetes insipidus', 'Syndrome of inappropriate antidiuretic hormone secretion (SIADH)']],
        'C3' => ['Thyroid gland', ['Hypothyroidism', 'Hyperthyroidism', 'Benign thyroid nodules', 'Malignant thyroid nodules']],
        'C4' => ['Parathyroid glands and metabolic osteopathies', ['Primary hyperparathyroidism', 'Secondary hyperparathyroidism', 'Hypoparathyroidism', 'Osteoporosis', 'Osteomalacia']],
        'C5' => ['Adrenal glands', ['Cushing’s syndrome', 'Hyperaldosteronism', 'Pheochromocytoma', 'Addison’s disease', 'Congenital adrenal hyperplasia']],
        'C6' => ['Gonads', ['Disorders of sexual differentiation', 'Male hypogonadism', 'Female hypogonadism', 'Disorders of the menstrual cycle']],
        'C7' => ['Growth and puberty disorders', ['Short stature', 'Tall stature', 'Delayed puberty', 'Precocious puberty']],
        'C8' => ['MEN and APS', ['Multiple endocrine neoplasia', 'Autoimmune polyendocrine syndromes']],
    ]],
    'D' => ['Gastroenterology', [
        'D1' => ['Esophageal diseases and motility', ['Dysphagia', 'Achalasia', 'Benign esophageal tumors', 'Malignant esophageal tumors']],
        'D2' => ['Gastric diseases', ['Acute gastritis', 'Chronic gastritis', 'Peptic ulcer disease', 'Gastroesophageal reflux disease', 'Gastric cancer']],
        'D3' => ['Intestinal diseases', ['Coeliac disease', 'Crohn’s disease', 'Ulcerative colitis', 'Irritable bowel syndrome', 'Colon cancer']],
        'D4' => ['Liver diseases', ['Acute viral hepatitis', 'Chronic viral hepatitis', 'Hepatic steatosis', 'Autoimmune hepatitis', 'Wilson disease', 'Hemochromatosis']],
    ]],
    'X' => ['Other / Outside official syllabus', [
        'X1' => ['Outside the official syllabus', []],
        'X2' => ['Unclassifiable / insufficient information', []],
    ]],
];
$subjects = [];
foreach ($T as $sid => [$sname, $topics]) {
    $ts = [];
    foreach ($topics as $tid => $t) {
        $subs = [];
        foreach ($t[1] as $k => $name) $subs[] = ['id' => $tid . '.' . ($k + 1), 'name' => $name, 'official' => true];
        $subs[] = ['id' => "$tid.0", 'name' => 'General / other', 'official' => false];
        $row = ['id' => $tid, 'name' => $t[0], 'official' => $sid !== 'X', 'subtopics' => $subs];
        if (isset($t[2])) $row['note'] = $t[2];
        $ts[] = $row;
    }
    $subjects[] = ['id' => $sid, 'name' => $sname, 'official' => $sid !== 'X', 'topics' => $ts];
}
file_put_contents(dirname(__DIR__, 2) . '/bank/taxonomy.json', json_encode([
    'schema' => 'emgbank.taxonomy/1',
    'source' => 'Official examination syllabus, section 9 of EndoMet_Gastro_Master_Prompt.docx',
    'notes' => [
        'Hierarchy: Subject → Topic → Subtopic. IDs are stable.',
        'Subtopic "<topic>.0 General / other" is an added catch-all for questions that fit the topic but none of its official subtopics.',
        'Subject X holds questions outside the official syllabus; they are preserved, never excluded.',
        'Classify by the principal knowledge required: medical management → Endocrinology/Gastroenterology/Internal Medicine; surgical management → General Surgery. Diabetes mellitus belongs to Internal Medicine in this syllabus.',
    ],
    'subjects' => $subjects,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo "taxonomy written\n";
