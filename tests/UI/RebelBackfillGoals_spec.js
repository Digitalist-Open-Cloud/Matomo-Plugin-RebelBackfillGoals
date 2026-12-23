describe('RebelBackfillGoals', function () {
    this.fixture = 'Piwik\\Plugins\\RebelBackfillGoals\\tests\\Fixtures\\VisitsBeforeGoals';

    before(function () {
        testEnvironment.pluginsToLoad = ['RebelBackfillGoals'];
        testEnvironment.save();
    });

    function texts(selector) {
        return page.evaluate((one) => [...document.querySelectorAll(one)]
            .map((element) => element.innerText.replace(/\s+/g, ' ').trim()), selector);
    }

    function set(selector, value) {
        return page.evaluate((one, to) => {
            const input = document.querySelector(one);
            input.value = to;
            input.dispatchEvent(new Event('change'));
        }, selector, value);
    }

    function waitForStatus(status) {
        return page.waitForFunction((expected) => {
            const run = document.querySelector('.rebelBackfillRun');
            return run && run.getAttribute('data-status') === expected;
        }, {}, status);
    }

    it('should be in the menu of goals', async function () {
        const params = 'idSite=1&period=day&date=2024-03-05';
        await page.goto(`?module=CoreHome&action=index&${params}#?${params}&category=Goals_Goals&subcategory=RebelBackfillGoals_Backfill`);
        await page.waitForSelector('.rebelBackfillRuns p');

        expect(await texts('#secondNavBar li.active ul a')).to.include('Backfill');
        expect(await texts('.rebelBackfillRuns')).to.deep.equal(['Nothing has been backfilled yet.']);
    });

    it('should not offer a goal that leaves no trace in the visits', async function () {
        expect(await texts('.rebelBackfillGoal option:disabled')).to.deep.equal(['By hand (cannot be backfilled)']);
    });

    it('should preview what a week would get and change nothing', async function () {
        await set('.rebelBackfillPreviewDay', '2024-03-06');
        await set('.rebelBackfillPreviewDays', '7');
        await page.click('.rebelBackfillPreview');
        await page.waitForSelector('.rebelBackfillExamples li');

        expect(await texts('.rebelBackfillNumber')).to.deep.equal(['2 conversions would be added', '$20 Revenue']);
        expect(await texts('.rebelBackfillBar')).to.deep.equal(['1 03-04', '1 03-05', '0 03-06']);
        expect(await texts('.rebelBackfillExamples li')).to.deep.equal([
            '2024-03-04 11:01:00 http://example.org/signup $10',
            '2024-03-05 00:30:00 http://example.org/signup $10',
        ]);
        expect(await texts('.rebelBackfillRuns')).to.deep.equal(['Nothing has been backfilled yet.']);
    });

    it('should add the conversions of the period', async function () {
        await set('.rebelBackfillFrom', '2024-03-04');
        await set('.rebelBackfillTo', '2024-03-06');
        expect(await texts('.rebelBackfillAdd')).to.deep.equal(['ADD CONVERSIONS FOR 3 DAYS']);

        await page.click('.rebelBackfillAdd');
        await waitForStatus('done');

        expect(await texts('.rebelBackfillRun')).to.deep.equal(['Signed up 2024-03-04 – 2024-03-06 · by superUserLogin 2 conversions · $20 Done UNDO']);
    });

    it('should find nothing more to add after that', async function () {
        await page.click('.rebelBackfillPreview');
        await page.waitForSelector('.rebelBackfillNote:not([hidden])');

        expect(await texts('.rebelBackfillNote')).to.deep.equal(['These days have no conversions to add.']);
    });

    it('should take the conversions away again', async function () {
        page.once('dialog', (dialog) => dialog.accept());
        await page.click('.rebelBackfillUndo');
        await waitForStatus('undone');

        expect(await texts('.rebelBackfillRun')).to.deep.equal(['Signed up 2024-03-04 – 2024-03-06 · by superUserLogin 2 conversions · $20 Undone']);

        await page.click('.rebelBackfillPreview');
        await page.waitForSelector('.rebelBackfillExamples li');
        expect(await texts('.rebelBackfillNumber')).to.deep.equal(['2 conversions would be added', '$20 Revenue']);
    });
});
