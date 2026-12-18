<?php

declare(strict_types=1);

use Sejongtf\LaravelConverse\Drivers\SynologyChat\MarkdownRenderer;

it('converts markdown to synology chat formatting', function (string $markdown, string $expected) {
    expect(MarkdownRenderer::render($markdown))->toBe($expected);
})->with([
    'bold' => ['**bold** and __also bold__', '*bold* and *also bold*'],
    'bold at line edges' => ["**First**\nLast **word**", "*First*\nLast *word*"],
    'bold glued to a Korean particle' => ['**3건**이 남았습니다', "*3건*\u{FEFF}이 남았습니다"],
    'bold after a letter' => ['total**3 items**', "total\u{FEFF}*3 items*"],
    'bold before punctuation' => ['**Approve**, **Reject**.', "*Approve*\u{FEFF}, *Reject*\u{FEFF}."],
    'adjacent bolds' => ['**A****B** end', "*A*\u{FEFF}*B* end"],
    'strikethrough' => ['~~Cancelled~~ Done', '~Cancelled~ Done'],
    'bold inside strikethrough' => ['~~**Cancel**~~led', "~*Cancel*~\u{FEFF}led"],
    'strikethrough inside bold' => ['**outer ~~inner~~** end', '*outer ~inner~* end'],
    'list' => ["- First\n+ Second\n* Third", "* First\n* Second\n* Third"],
    'list item with bold' => ['- **Approval** pending', '* *Approval* pending'],
    'nested and numbered lists' => ["  - Nested\n1. Numbered\n> - Quoted", "  - Nested\n1. Numbered\n> - Quoted"],
    'dashes that are not list items' => ["---\n-5 degrees\n-\t", "---\n-5 degrees\n-\t"],
    'code glued after text' => ['prefix`code`suffix (`grouped`) `start`', "prefix\u{FEFF}`code`suffix (\u{FEFF}`grouped`) `start`"],
    'code after bold' => ['**bold**`code`', "*bold*\u{FEFF}`code`"],
    'code block language' => ["```php\necho 1;\n```\n```\nplain text\n```", "```\necho 1;\n```\n```\nplain text\n```"],
    'quote' => ["> First line\n>\n> **Bold** quote", "> First line\n> \n> *Bold* quote"],
    'heading' => ["## Heading ##\nBody", "*Heading*\nBody"],
    'bold inside heading' => ['# **Approval** status', '*Approval status*'],
    'heading with a link' => ['# [Inbox](https://approvals.test)', '<https://approvals.test|Inbox>'],
    'link' => ['[Inbox](https://approvals.test/docs)', '<https://approvals.test/docs|Inbox>'],
    'image' => ['![Chart](https://approvals.test/chart.png)', '<https://approvals.test/chart.png|Chart>'],
    'link without label' => ['[](https://approvals.test)', '<https://approvals.test>'],
    'link label same as url' => ['[https://approvals.test](https://approvals.test)', '<https://approvals.test>'],
    'bold link label' => ['[**Important**](https://approvals.test)', '<https://approvals.test|Important>'],
    'bold around a link' => ['**[Inbox](https://approvals.test)** open', '<https://approvals.test|Inbox> open'],
    'bold around code' => ['**`code`** runs', '`code` runs'],
    'bold around a hashtag' => ['**Issue #12** closed', 'Issue #12 closed'],
    'separator in link label' => ['[a|b>c](https://approvals.test)', '<https://approvals.test|a b c>'],
    'non-http link' => ['[Email](mailto:a@b.test)', '[Email](mailto:a@b.test)'],
    'padded markers' => ['** spaces ** ~~ spaces ~~', '** spaces ** ~~ spaces ~~'],
    'marker characters in input' => ["\x1E**bold**\x1F\x1C\x1D end", '*bold* end'],
    'underscores inside words' => ['snake__case__name', 'snake__case__name'],
    'plain text' => ['Keep this * - > 1.', 'Keep this * - > 1.'],
]);

it('leaves code untouched', function () {
    $markdown = "`**x**` and [link](https://a.test)\n```\n# Comment\n- item **bold** [l](https://b.test)\n```";

    expect(MarkdownRenderer::render($markdown))
        ->toBe("`**x**` and <https://a.test|link>\n```\n# Comment\n- item **bold** [l](https://b.test)\n```");
});

it('bolds only text chat can render as bold', function () {
    expect(MarkdownRenderer::bold('Amount:'))->toBe('*Amount:*')
        ->and(MarkdownRenderer::bold(' Amount'))->toBe(' Amount')
        ->and(MarkdownRenderer::bold('a*b'))->toBe('a*b')
        ->and(MarkdownRenderer::bold("Two\nlines"))->toBe("Two\nlines")
        ->and(MarkdownRenderer::bold('Owner @u:5'))->toBe('Owner @u:5')
        ->and(MarkdownRenderer::bold(':smile: Done'))->toBe(':smile: Done')
        ->and(MarkdownRenderer::bold('https://a.test'))->toBe('https://a.test')
        ->and(MarkdownRenderer::bold('Email a@b.test'))->toBe('*Email a@b.test*');
});

it('builds links', function () {
    expect(MarkdownRenderer::link('https://a.test'))->toBe('<https://a.test>')
        ->and(MarkdownRenderer::link('https://a.test', ' label '))->toBe('<https://a.test|label>');
});
