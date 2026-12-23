import java.io.OutputStream;
import java.security.MessageDigest;
import java.util.HexFormat;
import java.util.jar.JarFile;
import java.util.regex.Pattern;

class VerifyBundleSigner {
    private static final Pattern SIGNATURE_METADATA = Pattern.compile(
        "META-INF/(MANIFEST\\.MF|[^/]+\\.(SF|RSA|DSA|EC))", Pattern.CASE_INSENSITIVE
    );

    public static void main(String[] args) throws Exception {
        var expected = args[1];
        var sha256 = MessageDigest.getInstance("SHA-256");
        var hex = HexFormat.of();
        boolean verifiedPayload = false;

        try (var bundle = new JarFile(args[0], true)) {
            var entries = bundle.entries();
            while (entries.hasMoreElements()) {
                var entry = entries.nextElement();
                if (entry.isDirectory() || SIGNATURE_METADATA.matcher(entry.getName()).matches()) {
                    continue;
                }

                // JarFile authenticates the entry as it is read, then exposes its verified signers.
                try (var contents = bundle.getInputStream(entry)) {
                    contents.transferTo(OutputStream.nullOutputStream());
                }
                var signers = entry.getCodeSigners();
                if (signers == null || signers.length != 1) {
                    throw new SecurityException("AAB signer does not match the release certificate for " + entry.getName());
                }
                var certificate = signers[0].getSignerCertPath().getCertificates().get(0);
                var digest = hex.formatHex(sha256.digest(certificate.getEncoded()));
                if (!digest.equals(expected)) {
                    throw new SecurityException("AAB signer does not match the release certificate for " + entry.getName());
                }
                verifiedPayload = true;
            }
        }

        if (!verifiedPayload) {
            throw new SecurityException("AAB contains no signed payload.");
        }
    }
}
