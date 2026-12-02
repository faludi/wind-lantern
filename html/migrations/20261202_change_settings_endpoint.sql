-- Update the default and migrate lanterns still using the previous default.
ALTER TABLE lanterns
    ALTER COLUMN settings_endpoint SET DEFAULT 'https://windlantern.wabitronics.com/lantern_checkin.php';

UPDATE lanterns
SET settings_endpoint = 'https://windlantern.wabitronics.com/lantern_checkin.php'
WHERE settings_endpoint = 'https://shinyshape.com/windlantern/lantern_checkin.php';
