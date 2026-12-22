/* Hotel guest fields
 * FILE: public/resources/hotel_guests.js */
(() => {
    const fields = document.getElementById('hotel-huespedes');
    const add = document.getElementById('hotel-agregar-huesped');
    const maxGuests = 198;
    if (!fields || !add) {
        return;
    }

    add.hidden = fields.children.length >= maxGuests;
    add.addEventListener('click', () => {
        if (fields.children.length >= maxGuests) {
            return;
        }
        const label = fields.lastElementChild.cloneNode(true);
        const input = label.querySelector('input');

        label.querySelector('span').textContent = fields.children.length + 1;
        input.value = '';
        fields.append(label);
        input.focus();
        add.hidden = fields.children.length >= maxGuests;
    });
})();
