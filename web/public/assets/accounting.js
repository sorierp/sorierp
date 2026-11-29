// Append a line using the same controls as the server-rendered rows.
const journalLines = document.getElementById('journal-lines');
const journalAdd = document.getElementById('journal-add');
journalAdd.hidden = false;
journalAdd.disabled = journalLines.children.length >= 100;
journalAdd.addEventListener('click', () => {
    const row = document.getElementById('journal-line').content.cloneNode(true);
    const index = journalLines.children.length;
    row.querySelectorAll('input').forEach(input => {
        input.name = input.name.replace('INDEX', String(index));
    });
    journalLines.append(row);
    journalLines.lastElementChild.querySelector('input').focus();
    journalAdd.disabled = journalLines.children.length >= 100;
});
