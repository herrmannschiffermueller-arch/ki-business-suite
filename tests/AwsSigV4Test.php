<?php
// Anmeldung bei AWS (Signature Version 4)

// Testfall „get-vanilla“ aus der SigV4-Testsuite von AWS (Dienst „service“, 30.08.2015 12:36:00 UTC)
$kopf = AwsSigV4::kopfzeilen('GET', 'https://example.amazonaws.com/', '', 'us-east-1', 'service', 'AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', gmmktime(12, 36, 0, 8, 30, 2015));
pruefe(in_array('x-amz-date: 20150830T123600Z', $kopf, true), 'SigV4: Zeitstempel');
pruefe(in_array('authorization: AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/service/aws4_request, SignedHeaders=host;x-amz-date, Signature=5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31', $kopf, true),
    'SigV4: Signatur entspricht dem AWS-Testfall get-vanilla');
