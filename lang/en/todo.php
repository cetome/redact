<?php

// "Elements to complete": everything still missing on one product version (App\Assessment\Remaining).
return [
    'title' => 'Elements to complete',
    'intro' => 'Everything still missing on this version, step by step. Each line opens the place to complete it.',
    'count' => '{1} 1 element to complete|[2,*] :count elements to complete',
    'see_all' => 'See the list',
    'open_step' => 'Open the step',
    'nothing' => 'Nothing left to complete',
    'nothing_help' => 'Every step of this version is complete.',
    'later' => 'After the rest',
    'missing' => 'Missing:',
    'columns' => [
        'what' => 'Element',
        'missing' => 'What is missing',
        'state' => 'State',
    ],
    'filter' => 'Filter the list',
    'filter_placeholder' => 'Requirement, asset, E.Info…',
    'filter_none' => 'No element matches',
    'description' => [
        'text' => 'Product description',
        'text_detail' => 'Describe what the product is',
        'identifier' => 'Model or identifier',
        'identifier_detail' => 'Add a model, or an identifier of this version',
    ],
    'scoping' => [
        'unanswered' => 'Scoping questions',
        'unanswered_detail' => 'Answer the questions that say which articles and parts of EN 18031 apply',
        'unconfirmed' => 'Scope to confirm',
        'unconfirmed_detail' => 'Check the articles and parts in scope, then confirm them',
        'stale' => 'Scope to confirm again',
        'stale_detail' => 'The scope changed since it was confirmed',
    ],
    'risks' => [
        'none' => 'Risk assessment',
        'none_detail' => 'No risk yet',
        'risk' => 'Risk :n',
        'fields' => [
            'impact' => 'impact',
            'likelihood' => 'likelihood',
            'articles' => 'article concerned',
            'remediation' => 'remediation',
            'residual' => 'residual level',
        ],
        'no_risk' => 'In scope, but no risk concerns this article',
        'risks_out_of_scope' => 'Risks concern this article, but the scoping leaves it out',
    ],
    'inventory' => [
        'empty' => 'Nothing listed: add entries, or say the product has none',
    ],
    'changes' => [
        'decide' => 'Significant change since version :label',
        'decide_detail' => 'Decide whether the change is significant',
    ],
    'evaluate' => [
        'not_started' => '{1} 1 decision tree not started|[2,*] :count decision trees not started',
        'incomplete' => 'The path or the outcome is missing',
        'invalid' => 'The outcome cannot be reached from the last question answered',
        'recheck' => 'Put back to re-check by the significant change: confirm it or change it',
        'unlinked' => 'To link in the inventory before its decision tree can be followed',
    ],
    'units' => [
        'inconclusive' => 'Recorded INCONCLUSIVE: a result is needed before approval',
    ],
    'conformity' => [
        'route' => 'Conformity assessment route',
        'route_detail' => 'Choose the route',
        'conflict' => 'Route to change',
    ],
    'review' => [
        'submit' => 'Submit for review',
        'submit_detail' => 'Once the rest is complete',
        'approve' => 'Final decision of the review',
        'approve_detail' => 'The version is in review',
    ],
    'declaration' => [
        'manufacturer' => 'Manufacturer’s name and address',
        'signatory' => 'Signatory and function',
        'place' => 'Place of issue',
        'date' => 'Date of issue',
        'field_detail' => 'Needed on the EU declaration of conformity',
        'certificate_detail' => 'Record it once the Notified Body issued it',
    ],
];
