import { useRef, useState } from 'react';
import { StyleSheet, TextInput, View } from 'react-native';
import { Couleurs, Polices } from '../theme';

/** Saisie PIN à 4 chiffres (remise physique) */
export default function PinInput({ onComplete }) {
  const [digits, setDigits] = useState(['', '', '', '']);
  const refs = [useRef(null), useRef(null), useRef(null), useRef(null)];

  const handle = (index, value) => {
    const clean = value.replace(/\D/g, '').slice(-1);
    const next = [...digits];
    next[index] = clean;
    setDigits(next);
    if (clean && index < 3) refs[index + 1].current?.focus();
    if (next.every((d) => d !== '')) onComplete?.(next.join(''));
  };

  const handleKey = (index, key) => {
    if (key === 'Backspace' && !digits[index] && index > 0) refs[index - 1].current?.focus();
  };

  return (
    <View style={styles.row}>
      {digits.map((d, i) => (
        <TextInput
          key={i}
          ref={refs[i]}
          style={[styles.box, d !== '' && styles.boxFilled]}
          value={d}
          onChangeText={(v) => handle(i, v)}
          onKeyPress={({ nativeEvent }) => handleKey(i, nativeEvent.key)}
          keyboardType="number-pad"
          maxLength={1}
          selectTextOnFocus
          textAlign="center"
          accessibilityLabel={`Chiffre ${i + 1}`}
        />
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', justifyContent: 'center', gap: 16 },
  box: {
    width: 64, height: 64, borderRadius: 32, borderWidth: 2, borderColor: Couleurs.slate,
    backgroundColor: Couleurs.white, fontFamily: Polices.jakarta, fontSize: 26, color: Couleurs.black,
  },
  boxFilled: { backgroundColor: Couleurs.red, borderColor: Couleurs.red, color: Couleurs.red },
});
