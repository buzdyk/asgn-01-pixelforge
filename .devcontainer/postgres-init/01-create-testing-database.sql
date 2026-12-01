-- The database of the tests of the primary checkout (DB_TEST_DATABASE in .env.example), next to the dev database pixelforge. The postgres image
-- runs this file once, on the first start with an empty data volume.
CREATE DATABASE pixelforge_testing OWNER pixelforge;
